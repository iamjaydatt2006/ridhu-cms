<?php

declare(strict_types=1);

/**
 * SEO preview for the article editor: POST title, content, category_id →
 * {"meta_title","meta_desc","meta_keywords","image_caption","source"} using the same rules as saving.
 * Read-only; the editor fills only the fields the author left empty.
 */
require __DIR__ . '/includes/guard.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$title   = trim((string) ($_POST['title'] ?? ''));
$content = (string) ($_POST['content'] ?? '');
$catId   = (int) ($_POST['category_id'] ?? 0);

$catName = '';
foreach (App\Categories::all() as $c) {
    if ((int) $c['id'] === $catId) {
        $catName = (string) $c['name'];
        break;
    }
}

$plain    = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($content), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
$subtitle = text_trim_words($plain, 200);

echo json_encode([
    'meta_title'    => $title !== '' ? text_trim_words($title, 60) : '',
    'meta_desc'     => text_trim_words($subtitle !== '' ? $subtitle : $title, 155),
    'meta_keywords' => '',   // tags are chosen by the editor (headline words made thin tag pages)
    'subtitle'      => $subtitle,
    'image_caption' => $title !== '' ? text_trim_words($title, 150) : '',
    'source'        => '',   // never guessed: attribution is entered by the editor
], JSON_UNESCAPED_UNICODE);
