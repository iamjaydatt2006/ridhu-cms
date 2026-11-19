<?php

declare(strict_types=1);

namespace App;

/**
 * Allow-list SVG cleaner for uploads. Keeps drawing elements and presentation attributes only.
 * Removed: scripts, event handlers, <style>, <foreignObject>, <image>, animation elements (they can
 * rewrite links), every link that does not point inside the file (#id), javascript:/data: values and
 * url() references to anything but #id. A DOCTYPE or entity declaration rejects the file outright
 * (entity expansion and external entities). Uploaded SVG is additionally served with a sandboxing
 * Content-Security-Policy (assets/uploads/.htaccess).
 */
final class SvgSanitizer
{
    private const ELEMENTS = ['svg', 'g', 'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textpath',
        'defs', 'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern', 'symbol', 'use', 'title', 'desc', 'marker',
        'filter', 'fegaussianblur', 'feoffset', 'feblend', 'feflood', 'fecomposite', 'fecolormatrix', 'femerge', 'femergenode', 'fedropshadow'];

    private const ATTRS = ['id', 'class', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'width', 'height', 'd', 'points',
        'viewbox', 'preserveaspectratio', 'transform', 'fill', 'fill-opacity', 'fill-rule', 'stroke', 'stroke-width', 'stroke-opacity',
        'stroke-linecap', 'stroke-linejoin', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-miterlimit', 'opacity', 'color', 'clip-path',
        'clip-rule', 'mask', 'filter', 'offset', 'stop-color', 'stop-opacity', 'gradientunits', 'gradienttransform', 'spreadmethod',
        'patternunits', 'patterncontentunits', 'patterntransform', 'clippathunits', 'maskunits', 'maskcontentunits', 'font-family', 'font-size',
        'font-weight', 'font-style', 'text-anchor', 'dominant-baseline', 'letter-spacing', 'dx', 'dy', 'rotate', 'textlength', 'href',
        'xlink:href', 'marker-start', 'marker-mid', 'marker-end', 'markerwidth', 'markerheight', 'refx', 'refy', 'orient', 'markerunits',
        'stddeviation', 'in', 'in2', 'result', 'mode', 'operator', 'k1', 'k2', 'k3', 'k4', 'values', 'type', 'flood-color', 'flood-opacity',
        'style', 'version', 'xmlns', 'xmlns:xlink', 'role', 'aria-label', 'aria-hidden', 'focusable', 'display', 'visibility', 'vector-effect'];

    /** @return string cleaned SVG markup @throws \RuntimeException when the file cannot be made safe */
    public static function clean(string $svg): string
    {
        if (strlen($svg) > 2 * 1024 * 1024) {
            throw new \RuntimeException('SVG files may be at most 2 MB.');
        }
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $svg)) {
            throw new \RuntimeException('SVG files with a DOCTYPE or entity declarations are not accepted.');
        }
        $dom = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $dom->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $dom->documentElement;
        if (!$ok || $root === null || strtolower($root->localName) !== 'svg') {
            throw new \RuntimeException('This is not a valid SVG file.');
        }
        self::walk($root);
        $root->setAttribute('xmlns', 'http://www.w3.org/2000/svg');
        $out = $dom->saveXML($root);
        if ($out === false || preg_match('/<script|javascript:|on[a-z]+\s*=/i', $out)) {
            throw new \RuntimeException('The SVG could not be cleaned safely.');
        }
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $out;
    }

    private static function walk(\DOMElement $el): void
    {
        foreach (iterator_to_array($el->attributes ?? []) as $a) {
            /** @var \DOMAttr $a */
            $name = strtolower($a->nodeName);
            $val  = trim($a->value);
            $bad  = !in_array($name, self::ATTRS, true)
                || preg_match('/(javascript|vbscript|data)\s*:/i', $val)
                || (in_array($name, ['href', 'xlink:href'], true) && !str_starts_with($val, '#'))
                || !self::localUrls($val)
                || ($name === 'style' && preg_match('/@import|expression\s*\(|behavior\s*:|\\\\/i', $val));
            if ($bad) {
                $el->removeAttributeNode($a);
            }
        }
        foreach (iterator_to_array($el->childNodes) as $c) {
            if ($c instanceof \DOMElement) {
                if (!in_array(strtolower($c->localName), self::ELEMENTS, true)) {
                    $el->removeChild($c);
                    continue;
                }
                self::walk($c);
            } elseif ($c instanceof \DOMComment || $c instanceof \DOMProcessingInstruction || $c instanceof \DOMCdataSection) {
                $el->removeChild($c);
            }
        }
    }

    /** Every url(...) in the value points inside the document (#id). */
    private static function localUrls(string $v): bool
    {
        if (!preg_match('/url\s*\(/i', $v)) {
            return true;
        }
        preg_match_all('/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/i', $v, $m);
        if (count($m[0]) !== preg_match_all('/url\s*\(/i', $v)) {
            return false;
        }
        foreach ($m[2] as $u) {
            if (!preg_match('/^#[\w.-]+$/', trim($u))) {
                return false;
            }
        }
        return true;
    }

    /** Intrinsic size from width/height, else the viewBox; [0, 0] when unknown. @return array{0:int,1:int} */
    public static function dimensions(string $svg): array
    {
        $num = static fn (string $attr): float => preg_match('/<svg[^>]*\s' . $attr . '\s*=\s*["\']\s*([\d.]+)\s*(px)?\s*["\']/i', $svg, $m) ? (float) $m[1] : 0.0;
        [$w, $h] = [$num('width'), $num('height')];
        if (($w <= 0 || $h <= 0) && preg_match('/<svg[^>]*\sviewBox\s*=\s*["\']\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $svg, $m)) {
            [$w, $h] = [(float) $m[1], (float) $m[2]];
        }
        return [(int) round($w), (int) round($h)];
    }
}
