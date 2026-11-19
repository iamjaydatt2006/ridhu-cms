<?php

declare(strict_types=1);

namespace App;

/**
 * HTML for the comment section. The page, the "load more" responses and a just-posted
 * comment all use the same functions, so what the server sends is always what the page shows.
 */
final class CommentView
{
    private const ICONS = ['heart', 'heart-o', 'reply', 'flag', 'ellipsis', 'link', 'pen', 'trash', 'chevron-up', 'chevron-down', 'check', 'comment'];

    /** Decorative icon that points at the sprite printed once by sprite(). */
    public static function ic(string $name, string $class = ''): string
    {
        return '<svg class="icon icon-' . $name . ($class !== '' ? ' ' . $class : '') . '" aria-hidden="true" focusable="false"><use href="#cmi-' . $name . '"/></svg>';
    }

    /** One hidden <svg> with a <symbol> per comment icon (Font Awesome paths from icon()). */
    public static function sprite(): string
    {
        $out = '';
        foreach (self::ICONS as $n) {
            if (preg_match('/viewBox="([^"]+)".*?<path d="([^"]+)"/', icon($n), $m)) {
                $out .= '<symbol id="cmi-' . $n . '" viewBox="' . $m[1] . '"><path fill="currentColor" d="' . $m[2] . '"/></symbol>';
            }
        }
        return '<svg class="cm-sprite" aria-hidden="true" focusable="false" width="0" height="0" style="position:absolute">' . $out . '</svg>';
    }

    /**
     * @param array{article:array<string,mixed>,url:string,actor:array<string,mixed>} $ctx
     */
    public static function badge(array $n, array $ctx): string
    {
        if (empty($n['user_id'])) {
            return '';
        }
        $label = (int) $n['user_id'] === (int) ($ctx['article']['author_id'] ?? 0) ? 'Author' : (in_array($n['u_role'] ?? '', ['admin', 'editor'], true) ? 'Editorial Team' : 'Staff');
        return '<span class="cm-badge">' . self::ic('check') . e($label) . '</span>';
    }

    /** One comment and everything below it. */
    public static function item(array $n, array $ctx, int $depthShown = 0): string
    {
        $cfg    = Comments::cfg();
        $id     = (int) $n['id'];
        $actor  = $ctx['actor'];
        $gone   = $n['status'] === 'deleted';
        $author = $gone ? '' : trim((string) ($n['author'] ?? '')) ;
        $author = $author !== '' ? $author : 'Guest';
        $ts     = (int) strtotime((string) $n['created_at']);
        $own    = !$gone && Comments::owns($n, $actor);
        $depth  = (int) $n['depth'];
        $canReply = !$gone && $cfg['replies'] && empty($ctx['closed']) && $depth < $cfg['max_depth'] && $n['status'] === 'approved';
        $window = $cfg['edit_window'] > 0 ? ($ts + $cfg['edit_window'] * 60 >= time()) : true;
        $canEdit   = $own && $cfg['allow_edit'] && $window;
        $canDelete = !$gone && (($own && $cfg['allow_delete']) || Comments::canModerate($actor));

        $h  = '<li class="cm' . ($gone ? ' cm-is-removed' : '') . '" id="comment-' . $id . '" data-id="' . $id . '" data-parent="' . (int) ($n['parent_id'] ?? 0) . '" data-depth="' . $depth . '">';
        $h .= '<article class="cm-body" tabindex="-1" aria-labelledby="cm-name-' . $id . '">';
        $h .= '<div class="cm-av' . (!empty($n['user_id']) ? ' cm-av-staff' : '') . '" aria-hidden="true">' . ($gone ? self::ic('comment') : e(mb_strtoupper(mb_substr($author, 0, 1)) ?: '?')) . '</div>';
        $h .= '<div class="cm-main">';

        if ($gone) {
            $h .= '<p class="cm-removed" id="cm-name-' . $id . '">This comment has been removed.</p>';
        } else {
            $h .= '<header class="cm-head"><span class="cm-name" id="cm-name-' . $id . '">' . e($author) . '</span>' . self::badge($n, $ctx);
            $h .= '<a class="cm-time" href="#comment-' . $id . '"><time datetime="' . e(date('c', $ts)) . '" title="' . e(date('j M Y, g:i A', $ts)) . '">' . e(time_ago((string) $n['created_at'])) . '</time></a>';
            if (!empty($n['edited_at'])) {
                $h .= '<span class="cm-edited" title="Edited ' . e(date('j M Y, g:i A', (int) strtotime((string) $n['edited_at']))) . '">Edited</span>';
            }
            $h .= '</header>';
            if ($n['parent_id'] !== null) {
                $pa = $n['parent_author'] ?? null;
                $h .= '<p class="cm-ctx">' . self::ic('reply') . ($pa !== null && $pa !== ''
                    ? 'Replying to <a href="#comment-' . (int) $n['parent_id'] . '">' . e((string) $pa) . '</a>'
                    : 'Replying to a removed comment') . '</p>';
            }
            $h .= '<div class="cm-text" id="cm-text-' . $id . '">' . nl2br(e((string) $n['body']), false) . '</div>';

            $h .= '<div class="cm-actions">';
            if ($cfg['likes']) {
                $likes = (int) $n['likes'];
                $on    = !empty($n['liked']);
                $h .= '<button type="button" class="cm-act cm-like' . ($on ? ' is-on' : '') . '" data-act="like" aria-pressed="' . ($on ? 'true' : 'false') . '" aria-label="' . e('Like comment by ' . $author . ', ' . $likes . ($likes === 1 ? ' like' : ' likes')) . '" data-author="' . e($author) . '">'
                    . self::ic('heart-o', 'i-off') . self::ic('heart', 'i-on') . '<span class="cm-lbl">Like</span><span class="cm-n">' . ($likes > 0 ? '(' . $likes . ')' : '') . '</span></button>';
            }
            if ($canReply) {
                $h .= '<button type="button" class="cm-act cm-reply" data-act="reply" aria-expanded="false" aria-controls="cm-slot-' . $id . '" aria-label="' . e('Reply to ' . $author) . '" data-author="' . e($author) . '">' . self::ic('reply') . '<span class="cm-lbl">Reply</span></button>';
            }
            if ($cfg['reports'] && !$own && $n['status'] === 'approved') {
                $h .= '<button type="button" class="cm-act cm-report" data-act="report" aria-haspopup="dialog" aria-label="' . e('Report comment by ' . $author) . '">' . self::ic('flag') . '<span class="cm-lbl">Report</span></button>';
            }
            $h .= '<div class="cm-menu-wrap"><button type="button" class="cm-act cm-more" data-act="more" aria-expanded="false" aria-controls="cm-menu-' . $id . '" aria-label="' . e('More actions for comment by ' . $author) . '">' . self::ic('ellipsis') . '</button>';
            $h .= '<ul class="cm-menu" id="cm-menu-' . $id . '" hidden>';
            $h .= '<li><button type="button" data-act="copy">' . self::ic('link') . 'Copy link</button></li>';
            if ($canEdit) {
                $h .= '<li><button type="button" data-act="edit">' . self::ic('pen') . 'Edit</button></li>';
            }
            if ($canDelete) {
                $h .= '<li><button type="button" data-act="delete">' . self::ic('trash') . 'Delete</button></li>';
            }
            $h .= '</ul></div>';
            $h .= '</div>';
            $h .= '<div class="cm-slot" id="cm-slot-' . $id . '"></div>';
        }

        $kids   = max(count($n['children']), (int) ($n['reply_count'] ?? 0));
        $hasKid = $n['children'] !== [] || $kids > 0;
        if ($hasKid) {
            $h .= '<button type="button" class="cm-toggle" data-act="toggle" aria-expanded="true" aria-controls="cm-kids-' . $id . '" data-count="' . $kids . '">'
                . self::ic('chevron-up') . '<span class="cm-toggle-t">Hide ' . ($kids === 1 ? '1 reply' : $kids . ' replies') . '</span></button>';
        }
        $h .= '</div></article>';

        $h .= '<ol class="cm-kids" id="cm-kids-' . $id . '">';
        foreach ($n['children'] as $c) {
            $h .= self::item($c, $ctx, $depthShown + 1);
        }
        if ($n['parent_id'] === null && ($n['thread_hidden'] ?? 0) > 0) {
            $h .= self::moreRepliesItem($id, (int) $n['last_reply_id'], (int) $n['thread_hidden']);
        }
        $h .= '</ol></li>';
        return $h;
    }

    public static function moreRepliesItem(int $rootId, int $after, int $remaining): string
    {
        return '<li class="cm-more-li"><button type="button" class="cm-more-replies" data-act="more-replies" data-root="' . $rootId . '" data-after="' . $after . '">'
            . self::ic('chevron-down') . '<span>View ' . ($remaining === 1 ? '1 more reply' : $remaining . ' more replies') . '</span></button></li>';
    }

    /** @param array<int,array<string,mixed>> $nodes */
    public static function list(array $nodes, array $ctx): string
    {
        $h = '';
        foreach ($nodes as $n) {
            $h .= self::item($n, $ctx);
        }
        return $h;
    }

    /**
     * The shared comment / reply form.
     *
     * @param array{parent?:?int,suffix?:string,old?:array<string,string>,errors?:array<string,string>,reply_name?:string} $o
     */
    public static function form(array $ctx, array $o = []): string
    {
        $cfg    = Comments::cfg();
        $actor  = $ctx['actor'];
        $parent = $o['parent'] ?? null;
        $sfx    = (string) ($o['suffix'] ?? '0');
        $old    = $o['old'] ?? ['name' => '', 'email' => '', 'body' => ''];
        $err    = $o['errors'] ?? [];
        $reply  = $parent !== null || $sfx === '__P__';
        $p      = 'cmf-' . $sfx . '-';
        $sd = static fn (string $f): string => isset($err[$f]) ? ' aria-invalid="true"' : '';
        $ds = static fn (string $f, string $extra = ''): string => trim((isset($err[$f]) ? $p . $f . '-err ' : '') . $extra) !== ''
            ? ' aria-describedby="' . e(trim((isset($err[$f]) ? $p . $f . '-err ' : '') . $extra)) . '"' : '';
        $er = static fn (string $f): string => isset($err[$f]) ? '<p class="field-err" id="' . $p . $f . '-err" role="alert">' . e($err[$f]) . '</p>' : '';

        $h  = '<form class="cm-form' . ($reply ? ' cm-form-reply' : '') . '" method="post" action="' . e($ctx['url']) . '#comments" novalidate data-article="' . (int) $ctx['article']['id'] . '" data-parent="' . ($parent !== null ? (int) $parent : '') . '" data-max="' . (int) $cfg['max_len'] . '" data-min="' . (int) $cfg['min_len'] . '">';
        $h .= csrf_field();
        $h .= '<input type="hidden" name="article_id" value="' . (int) $ctx['article']['id'] . '">';
        $h .= '<input type="hidden" name="parent_id" value="' . ($parent !== null ? (int) $parent : ($sfx === '__P__' ? '__P__' : '')) . '">';
        if ($reply) {
            $h .= '<p class="cm-form-ctx" id="' . $p . 'ctx">' . icon('reply') . 'Replying to <strong class="cm-form-to">' . e((string) ($o['reply_name'] ?? '')) . '</strong></p>';
        }
        $h .= '<div class="field"><label class="field-label" for="' . $p . 'body">' . ($reply ? 'Your reply' : 'Comment') . ' <span class="req" aria-hidden="true">*</span></label>';
        $h .= '<textarea class="input cm-input" id="' . $p . 'body" name="body" rows="' . ($reply ? 3 : 4) . '" required aria-required="true" data-count="' . $p . 'count"' . $sd('body') . $ds('body', $p . 'count') . '>' . e($old['body'] ?? '') . '</textarea>';
        $h .= $er('body');
        $h .= '<p class="cm-count" id="' . $p . 'count"><span class="cm-count-n">' . mb_strlen((string) ($old['body'] ?? '')) . '</span> / ' . number_format($cfg['max_len']) . ' characters<span class="visually-hidden">, at least ' . $cfg['min_len'] . ' required</span></p></div>';

        if ($actor['staff']) {
            $u = Auth::user() ?? [];
            $h .= '<p class="cm-as">Commenting as <strong>' . e((string) ($u['name'] ?? 'Staff')) . '</strong> (signed in)</p>';
        } else {
            $h .= '<div class="cf-row"><div class="field"><label class="field-label" for="' . $p . 'name">Name <span class="req" aria-hidden="true">*</span></label>';
            $h .= '<input class="input" id="' . $p . 'name" name="name" type="text" maxlength="80" autocomplete="name" required aria-required="true" value="' . e($old['name'] ?? '') . '"' . $sd('name') . $ds('name') . '>' . $er('name') . '</div>';
            $h .= '<div class="field"><label class="field-label" for="' . $p . 'email">Email <span class="req" aria-hidden="true">*</span></label>';
            $h .= '<input class="input" id="' . $p . 'email" name="email" type="email" maxlength="160" autocomplete="email" required aria-required="true" value="' . e($old['email'] ?? '') . '"' . $sd('email') . $ds('email', $p . 'priv') . '>' . $er('email');
            $h .= '<p class="field-help" id="' . $p . 'priv">' . icon('check') . 'Your email address will not be published.</p></div></div>';
        }
        $h .= '<div class="hp-field" aria-hidden="true"><label>Website<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
        $h .= '<div class="form-actions"><button class="btn btn-primary cm-submit" type="submit" name="comment_submit" value="1">' . icon('paper-plane') . '<span>' . ($reply ? 'Post reply' : 'Post comment') . '</span></button>';
        if ($reply) {
            $h .= '<button class="btn btn-secondary cm-cancel" type="button" data-act="cancel">Cancel</button>';
        }
        $h .= '<span class="cm-spin" hidden>' . icon('spinner') . '</span></div>';
        $h .= '<div class="cm-form-msg" role="status" aria-live="polite">' . (isset($err['form']) ? '<p class="field-err" role="alert">' . e($err['form']) . '</p>' : '') . '</div>';
        if (!$reply && $cfg['moderation'] && !$actor['staff']) {
            $h .= '<p class="field-help cm-note"><span class="req" aria-hidden="true">*</span> Required. Comments appear after review.</p>';
        }
        return $h . '</form>';
    }

    /**
     * Schema.org Comment objects for exactly the comments that are rendered. Removed comments
     * are skipped (their replies move up to the nearest comment that is shown).
     *
     * @param array<int,array<string,mixed>> $nodes
     * @return array<int,array<string,mixed>>
     */
    public static function jsonLd(array $nodes, string $pageUrl, string $inLanguage, ?string $parentId = null): array
    {
        $out = [];
        foreach ($nodes as $n) {
            $id = (int) $n['id'];
            if ($n['status'] !== 'approved') {
                foreach (self::jsonLd($n['children'], $pageUrl, $inLanguage, $parentId) as $k) {
                    $out[] = $k;
                }
                continue;
            }
            $self = $pageUrl . '#comment-' . $id;
            $name = trim((string) ($n['author'] ?? ''));
            $o = [
                '@type'         => 'Comment',
                '@id'           => $self,
                'url'           => $self,
                'text'          => (string) $n['body'],
                'datePublished' => date('c', (int) strtotime((string) $n['created_at'])),
            ];
            if ($name !== '') {
                $o['author'] = ['@type' => 'Person', 'name' => $name];
            }
            if (!empty($n['edited_at'])) {
                $o['dateModified'] = date('c', (int) strtotime((string) $n['edited_at']));
            }
            if ($parentId !== null) {
                $o['parentItem'] = ['@id' => $parentId];
            }
            if ($inLanguage !== '') {
                $o['inLanguage'] = $inLanguage;
            }
            if ((int) $n['likes'] > 0) {
                $o['interactionStatistic'] = [
                    '@type' => 'InteractionCounter',
                    'interactionType' => 'https://schema.org/LikeAction',
                    'userInteractionCount' => (int) $n['likes'],
                ];
            }
            $kids = self::jsonLd($n['children'], $pageUrl, $inLanguage, $self);
            if ($kids !== []) {
                $o['comment'] = $kids;
                $o['commentCount'] = count($kids);
            }
            $out[] = $o;
        }
        return $out;
    }
}
