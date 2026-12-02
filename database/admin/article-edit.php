<?php

declare(strict_types=1);

require __DIR__ . '/includes/guard.php';

use App\Articles;
use App\Categories;
use App\Users;

$id      = (int) ($_GET['id'] ?? 0);
$editing = $id > 0;
$article = $editing ? Articles::adminFind($id) : null;

if ($editing && $article === null) {
    http_response_code(404);
    exit('Article not found.');
}

$categories = Categories::all();
$authors    = Users::authors();
$errors     = [];

$me         = App\Auth::user() ?? [];
$isReporter = App\Auth::isContributor();   // reporters and authors: can only open their own news
$mustReview = !App\Auth::can('publish');   // no "Publish directly" right (Admin → Permissions) → news is sent for review

// Reporters and authors open the stories they work on: credited, on the story's team, or assigned (App\Collab\Access).
if ($editing && !App\Collab\Access::canOpen($id)) {
    http_response_code(403);
    exit('You can only open stories you work on (credited, on the team or assigned to you).');
}

// Defaults for a new article (also used to repopulate on validation error).
$form = [
    'title'         => $article['title']         ?? '',
    'slug'          => $article['slug']          ?? '',
    'subtitle'      => $article['subtitle']       ?? '',
    'content'       => $article['content']        ?? '',
    'featured_image'=> $article['featured_image'] ?? '',
    'image_caption' => $article['image_caption']  ?? '',
    'category_id'   => (int) ($article['category_id'] ?? ($categories[0]['id'] ?? 0)),
    'author_id'     => (int) ($article['author_id'] ?? (App\Auth::id() ?? 0)),
    'type'          => $article['type']           ?? (($_GET['type'] ?? '') === 'live_blog' ? 'live_blog' : 'article'),
    'status'        => $article['status']         ?? 'draft',   // new stories start as drafts; publishing is always an explicit action
    'is_breaking'   => (int) ($article['is_breaking'] ?? 0),
    'is_featured'   => (int) ($article['is_featured'] ?? 0),
    'is_trending'   => (int) ($article['is_trending'] ?? 0),
    'video_url'     => $article['video_url']      ?? '',
    'source'        => $article['source']         ?? '',
    'meta_title'    => $article['meta_title']     ?? '',
    'meta_desc'     => $article['meta_desc']      ?? '',
    'meta_keywords' => $article['meta_keywords']  ?? '',
    'image_alt'     => $article['image_alt']      ?? '',
    'image_credit'  => $article['image_credit']   ?? '',
    'focus_keyword' => $article['focus_keyword']  ?? '',
    'robots'        => $article['robots']         ?? '',
    'schema_type'   => (string) ($article['schema_type'] ?? '') ?: 'NewsArticle',
    'canonical_url' => $article['canonical_url']  ?? '',
    'og_title'      => $article['og_title']       ?? '',
    'og_desc'       => $article['og_desc']        ?? '',
    'og_image'      => $article['og_image']       ?? '',
    'twitter_title' => $article['twitter_title']  ?? '',
    'twitter_desc'  => $article['twitter_desc']   ?? '',
    'twitter_image' => $article['twitter_image']  ?? '',
    'published_at'  => isset($article['published_at']) && $article['published_at']
                        ? date('Y-m-d\TH:i:s', strtotime((string) $article['published_at'])) : '',
];

$extraCats = ($article['id'] ?? 0) ? Articles::additionalCategoryIds((int) $article['id']) : [];

/* ---- Newsroom collaboration (src/Collab): credits, versions, assignment, team ---- */
$meId        = (int) (App\Auth::id() ?? 0);
// Working copy of a new story (?draft=KEY, issued by the autosave): only the signed-in person's own copy is ever read.
$draftKey    = !$editing && preg_match('/^[a-f0-9]{32}$/', (string) ($_GET['draft'] ?? $_POST['draft_key'] ?? '')) ? (string) ($_GET['draft'] ?? $_POST['draft_key']) : null;
$draftRow    = App\Collab\Drafts::get($editing ? $id : null, $draftKey, $meId);
if (!$editing && $draftKey !== null && $draftRow === null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $draftKey = null;                                   // gone (saved or discarded elsewhere): a fresh new story
}
// A fresh new story gets its draft key now (nothing is stored until the first autosave), so every autosave, also one
// sent while the page closes, and the Save button use the same key: one working copy per story, settled on Save.
$issuedKey   = !$editing && $draftKey === null ? App\Collab\Drafts::issueKey($meId) : null;
$checkpointId = max(0, (int) ($_GET['checkpoint'] ?? 0));   // "Load into the editor" from the history page
$credits     = $editing ? App\Collab\Credits::forArticle($id) : [];
$creditList  = $editing ? array_map(static fn (array $c): array => ['user_id' => (int) $c['user_id'], 'role' => (string) $c['role']], $credits)
                        : [['user_id' => (int) $form['author_id'], 'role' => 'lead']];
$canCredit   = App\Collab\Access::canCredit();
$canAssign   = App\Collab\Access::canAssign();
$canEditStory = !$editing || App\Collab\Access::canEdit($article);
$baseVersion = $editing ? (int) ($article['version'] ?? 1) : 0;
$assign      = $editing ? App\Collab\Assignments::get($id) : null;
$team        = $editing ? App\Collab\Assignments::team($id) : [];
$conflict    = null;      // set when a save meets a newer version it cannot merge automatically
$resolvedRev = 0;         // the conflict revision whose resolution is being saved
$mergeNote   = '';
$hashOf      = static fn (array $v): string => sha1((string) json_encode($v, JSON_UNESCAPED_UNICODE));
// untracked option groups: written only if nobody changed them since this person opened the story
$pushHash    = static fn (int $aid): string => $hashOf(array_values((array) (App\Database::selectOne('SELECT push_option, push_title, push_body FROM articles WHERE id = :i', [':i' => $aid]) ?? [])));
$liveHash    = static fn (int $aid): string => $hashOf(App\LiveBlogs::meta($aid));
$skipped     = [];
$live      = App\LiveBlogs::meta($editing ? $id : 0);   // coverage fields (only used for live blogs)
$kitX      = App\ArticleKit\Extras::load($editing ? $id : 0);              // Article experience: switches, takeaways, audio, ads
$kitCor    = App\ArticleKit\Extras::corrections($editing ? $id : 0, false); // corrections & updates log (all, also hidden)
$liveErrs  = [];
$askDuplicate = false;

$status   = (string) ($article['status'] ?? 'draft');
$isOwner  = !$editing || (int) ($article['author_id'] ?? 0) === (int) (App\Auth::id() ?? 0) || App\Collab\Access::isMember($id);
$wfAllowed = App\Workflow::allowed($status, $isOwner);
$flash    = $_SESSION['_admin_flash'] ?? null;
$flashErr = $_SESSION['_admin_flash_err'] ?? null;
unset($_SESSION['_admin_flash'], $_SESSION['_admin_flash_err']);

if ($editing && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['resolve_conflict'])) {
    /* A conflicting save is being resolved: apply the person's choices to the stored merge and show the result in the
       form (nothing is written yet; the next Save writes it against the version it was resolved with). */
    csrf_check();
    $rev = App\Collab\Revisions::get((int) $_POST['resolve_conflict']);
    if ($rev === null || (int) $rev['article_id'] !== $id || $rev['kind'] !== 'conflict' || (int) $rev['user_id'] !== $meId || !is_array($rev['state'])) {
        http_response_code(403);
        exit('That conflict does not belong to you or to this story.');
    }
    $choices = [];
    foreach ((array) ($_POST['pick'] ?? []) as $k => $v) {
        if (preg_match('/^(f:[a-z_]{2,30}|c:\d{1,4})$/', (string) $k) && in_array($v, ['mine', 'theirs', 'both'], true)) {
            $choices[(string) $k] = (string) $v;
        }
    }
    $resolved = App\Collab\Merge::resolve($rev['state'], $choices);
    $tf = App\Collab\Save::toForm($resolved, $form);
    $form = $tf['form'];
    $extraCats = $tf['extraCats'];
    $creditList = $tf['credits'] !== [] ? $tf['credits'] : $creditList;
    $form['author_id'] = $tf['primary'] ?: (int) $form['author_id'];
    $adsOffVal = $tf['adsOff'];
    $mineKit = (string) ($rev['data']['kit'] ?? '');
    if (($resolved['kit'] ?? '') === $mineKit && isset($rev['state']['post_kit'][0], $rev['state']['post_kit'][1])) {
        [$kitX, $kitCor] = [(array) $rev['state']['post_kit'][0], (array) $rev['state']['post_kit'][1]];
    } else {
        [$kitX, $kitCor] = [$tf['kit'], $tf['kitCor']];
    }
    $kitCor = array_map(static fn (array $c): array => $c + ['editor_name' => ''], $kitCor);
    $baseVersion = (int) ($rev['state']['theirs_version'] ?? $baseVersion);
    $resolvedRev = (int) $rev['id'];
    $flash = 'Your choices are applied below. Nothing is saved yet: check the story, then Save.';
} elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    csrf_check();
    // Which button was pressed: "save" keeps the current status; anything else is a workflow action.
    $wfAction = (string) ($_POST['wf_action'] ?? 'save');
    if ($wfAction !== 'save' && $wfAction !== 'preview' && !isset(App\Workflow::ACTIONS[$wfAction])) {
        $wfAction = 'save';
    }

    foreach (array_keys($form) as $k) {
        $form[$k] = is_string($_POST[$k] ?? null) ? trim((string) $_POST[$k]) : ($_POST[$k] ?? $form[$k]);
    }
    // One category list: every ticked category; the main one (★) sets the URL & badge.
    $picked = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['categories'] ?? [])))));
    $form['category_id'] = (int) ($_POST['category_id'] ?? 0);
    if (!in_array($form['category_id'], $picked, true)) {
        $form['category_id'] = $picked[0] ?? 0;
    }
    // the version this form was opened with; a form from before version tracking (no field) counts as current only
    // while the story has no history yet, i.e. nobody can have saved it in between
    $baseVersion = !$editing ? 0 : (isset($_POST['base_version']) ? max(0, (int) $_POST['base_version'])
        : (App\Collab\Revisions::count($id) === 0 ? (int) ($article['version'] ?? 1) : 0));
    $resolvedRev = max(0, (int) ($_POST['resolved_rev'] ?? 0));
    $adsOffVal   = isset($_POST['ads_off']);
    // Byline: people with the "credits" right choose who is credited, roles, order and the primary author;
    // everyone else keeps the story's credits as they are (a new story is credited to its writer).
    if ($canCredit && isset($_POST['authors'])) {
        [$creditList, $form['author_id'], $creditErr] = App\Collab\Credits::fromPost($_POST, $credits);
        $errors = array_merge($errors, $creditErr);
    } elseif ($canCredit && isset($_POST['author_id'])) {
        // older forms and scripts: one author_id becomes the primary author, other credits stay
        $form['author_id'] = (int) $_POST['author_id'];
        $creditList = array_values(array_filter($creditList, static fn (array $c): bool => $c['user_id'] !== (int) $form['author_id'] && $c['user_id'] !== (int) ($article['author_id'] ?? 0)));
        array_unshift($creditList, ['user_id' => (int) $form['author_id'], 'role' => 'lead']);
    } else {
        $form['author_id'] = $editing ? (int) $article['author_id'] : $meId;
        if (!$editing) {
            $creditList = [['user_id' => $meId, 'role' => 'lead']];
        }
    }
    $form['is_breaking'] = isset($_POST['is_breaking']) ? 1 : 0;
    $form['is_featured'] = isset($_POST['is_featured']) ? 1 : 0;
    $form['is_trending'] = isset($_POST['is_trending']) ? 1 : 0;
    $extraCats           = array_values(array_diff($picked, [$form['category_id']]));
    if (is_array($_POST['live'] ?? null)) {
        $live = array_merge($live, $_POST['live']);
        unset($live['team']);                                  // the legacy column is never changed from this form
        $liveTeams = array_values(array_filter((array) ($_POST['live']['teams'] ?? []), 'is_scalar'));
    }

    // Without the "Publish directly" right (Admin → Permissions) nobody can publish, only save a draft or send it
    // for review; a live story (published, scheduled, archived) changes only with the publish right.
    if ($editing && !$canEditStory && $wfAction !== 'preview') {
        $errors[] = 'This story is ' . strtolower(App\Workflow::STATUSES[$status] ?? $status) . '. Only people with the publish right can change it; leave a comment or a suggested edit instead.';
    }
    $form['status'] = $status;   // status only changes through a workflow action (below)

    // ---- Validation ----
    if ($form['type'] === 'live_blog' && isset($liveTeams)) {
        [, $teamErrs] = App\EditorialTeams::setForBlog($editing ? (int) $id : 0, $liveTeams, false);   // check only
        foreach ($teamErrs as $te) { $errors[] = $te; }
    }
    if ($form['title'] === '') {
        $errors[] = 'Title is required.';
    }
    // A draft can be saved with just a headline; anything heading for review or the site needs the story itself.
    if ($form['content'] === '' && !in_array($wfAction, ['save', 'save_draft', 'preview', 'unpublish', 'archive', 'restore', 'reject'], true)) {
        $errors[] = 'Content is required.';
    }
    if ($form['title'] !== '' && mb_strlen((string) $form['title']) > 255) {
        $errors[] = 'Title is too long (255 characters at most).';
    }
    if ($form['slug'] !== '' && !preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', (string) $form['slug'])) {
        $errors[] = 'Slug may contain only lowercase letters, numbers and single hyphens (for example: city-news-update).';
    }
    if ($wfAction === 'reject' && trim((string) ($_POST['review_note'] ?? '')) === '') {
        $errors[] = 'Please write a reason for rejecting the story.';
    }
    if ($wfAction !== 'save' && $wfAction !== 'preview' && $editing && !in_array($wfAction, $wfAllowed, true)) {
        $errors[] = 'That action is not available for this story.';
    }
    if ($form['category_id'] <= 0) {
        $errors[] = 'Please choose a category.';
    }
    if ($form['author_id'] <= 0) {
        $errors[] = 'Please choose an author.';
    }
    if (!in_array($form['type'], ['article', 'video', 'photo', 'web_story', 'live_blog'], true)) {
        $form['type'] = 'article';
    }
    // Canonical override: full https URL on a public host (blocks localhost / scheme injection).
    if ($form['canonical_url'] !== '' && (!preg_match('#^https://[^\s"<>]+$#i', (string) $form['canonical_url'])
            || App\Seo::isLocalHost((string) parse_url((string) $form['canonical_url'], PHP_URL_HOST)))) {
        $errors[] = 'Canonical URL must be a full https:// address on a public domain (or leave it blank).';
    }
    foreach (['og_image' => 'Social image', 'twitter_image' => 'X image'] as $k => $lbl) {
        if ($form[$k] !== '' && !preg_match('#^(https://[^\s"<>]+|/?assets/uploads/[A-Za-z0-9._/-]+)$#', (string) $form[$k])) {
            $errors[] = $lbl . ' must be an https:// URL or an uploaded image.';
        }
    }
    $form['robots'] = $form['robots'] === 'noindex' ? 'noindex' : '';
    $form['schema_type'] = isset(App\Articles::SCHEMA_TYPES[(string) ($_POST['schema_type'] ?? '')]) ? (string) $_POST['schema_type'] : 'NewsArticle';
    // A second story with the same headline or text is usually a double submission — ask first.
    if (!$editing && $errors === [] && empty($_POST['confirm_duplicate'])) {
        try {
            $dupCheck = Articles::duplicates((string) $form['title'], (string) $form['content']);
        } catch (Throwable $e) {
            // the check is a safeguard against double submissions: when it cannot run, the story is still saved
            $ref = App\AppErrors::record($e)['ref'];
            error_log('[duplicates] check before saving a new story failed [ref ' . $ref . ']: ' . App\AppErrors::redact($e->getMessage()));
            $dupCheck = [];
        }
        foreach ($dupCheck as $dup) {
            if ($dup['reason'] !== 'same meta description') {
                $errors[] = 'This looks like a duplicate of “' . $dup['title'] . '” (#' . $dup['id'] . ', ' . $dup['status'] . ': ' . $dup['reason'] . '). Tick “This is a separate story” to save it anyway.';
                $askDuplicate = true;
                break;
            }
        }
    }
    // Article experience fields: validated with the story, saved after it in one transaction
    [$kitIn, $kitCorIn, $kitErr] = App\ArticleKit\Extras::fromPost($_POST, (int) App\Auth::id());
    $errors = array_merge($errors, $kitErr);
    $kitX = $kitIn;
    $kitCor = array_map(static fn (array $c): array => $c + ['editor_name' => ''], $kitCorIn);
    // Assignment (people with the "assign" right): reporter, team, editor, priority, deadline, instructions
    $assignIn = null;
    if ($canAssign && is_array($_POST['assign'] ?? null) && !empty($_POST['assign']['on'])) {
        [$assignIn, $assignErr] = App\Collab\Assignments::fromPost($_POST['assign']);
        $errors = array_merge($errors, $assignErr);
        // an untouched, empty assignment box on a story that has no assignment creates nothing
        if ($assign === null && !$assignIn['reporter_id'] && !$assignIn['editor_id'] && $assignIn['team'] === [] && !$assignIn['deadline'] && $assignIn['instructions'] === '') {
            $assignIn = null;
        }
    }

    // Only allow http(s) video URLs — blocks javascript:/data: scheme injection.
    if ($form['video_url'] !== '' && !preg_match('#^https?://#i', (string) $form['video_url'])) {
        $errors[] = 'Video URL must start with http:// or https://.';
    }

    // Sanitise exactly as on save, so the preview shows what will be stored (and render sanitises again).
    $rawContent      = (string) $form['content'];
    $form['content'] = App\Html::forStorage($rawContent);
    $stripped        = App\Html::removed($rawContent, (string) $form['content']);

    if ($wfAction === 'preview') {
        $tok = bin2hex(random_bytes(12));
        $_SESSION['_preview'] = array_slice((array) ($_SESSION['_preview'] ?? []), -4, null, true) + [$tok => $form + ['_id' => $editing ? $id : 0, '_kit' => [$kitIn, $kitCor], '_credits' => $creditList]];
        redirect(article_url($editing ? (string) $article['slug'] : 'preview') . '?preview=' . $tok);
    }

    if ($errors === []) {
        // Permanent slug "{headline-words}-{timestamp}" (see Articles::buildSlug): created once, kept on edit;
        // a published story whose slug an editor changes keeps its old URL as a 301 redirect.
        $form['slug'] = Articles::buildSlug((string) $form['slug'], (string) $form['title'], $editing ? $id : 0, $editing ? (string) $article['slug'] : null);

        // published_at: normalise; default to now when publishing without a date.
        if ($form['published_at'] !== '') {
            $ts = strtotime((string) $form['published_at']);
            $form['published_at'] = $ts ? date('Y-m-d H:i:s', $ts) : '';
            // The original publication time is never shifted by an edit: a value that matches the stored one
            // to the minute (browsers may drop the seconds) keeps the stored value exactly.
            $orig = (string) ($article['published_at'] ?? '');
            if ($editing && $orig !== '' && $ts && date('Y-m-d H:i', $ts) === date('Y-m-d H:i', (int) strtotime($orig))) {
                $form['published_at'] = $orig;
            }
        } elseif ($editing && !empty($article['published_at'])) {
            $form['published_at'] = (string) $article['published_at'];   // field cleared: keep the first publication time
        }
        if ($form['status'] !== 'published' && $form['status'] !== 'scheduled' && !$editing) {
            $form['published_at'] = '';   // set when the story is actually published or scheduled
        }

        // Reading time from word count if not editing-provided.
        $words = text_word_count((string) $form['content']);
        $form['reading_time'] = max(1, (int) ceil($words / 200));

        // Auto-generate excerpt + SEO meta when left blank (preserves any manual values).
        $plain = trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $form['content'])));
        if ($form['subtitle'] === '')      { $form['subtitle']   = text_trim_words($plain, 200); }
        // SEO title / description / social fields stay empty unless an editor sets them: App\Seo generates
        // them from the headline and summary at render time, so they never drift out of sync.
        // Tags and the source line are left as the editor wrote them. They used to be filled in automatically
        // (headline words became tags, a guessed city or the site name became the "source"), which created
        // thin tag pages such as /tag/as and attributed stories to sources nobody entered.

        /* Versioned write (src/Collab/Save.php): the story row is locked, the version the form was loaded with is
           compared with the stored one, and a stale save is merged with the newer version or kept as a conflict. */
        $mine = App\Collab\Revisions::fromForm($form, $extraCats, $creditList, $adsOffVal, $kitIn, $kitCorIn);
        $kitSave = [$kitIn, $kitCorIn];
        $saveKind = 'save';
        $pushPost = [(string) ($_POST['push_option'] ?? 'default'), (string) ($_POST['push_title'] ?? ''), (string) ($_POST['push_body'] ?? '')];
        $livePost = is_array($_POST['live'] ?? null) ? $_POST['live'] : null;
        $pdo = App\Database::pdo();
        $storyBefore = App\StoryInvalidation::begin($editing ? (int) $id : null);   // the cached pages this save makes stale are dropped once, after the commit
        $storyDone = false;
        $pdo->beginTransaction();
        try {
            $before = [];
            $curVersion = 0;
            if ($editing) {
                $curVersion = App\Collab\Revisions::version($id, true);
                $before = App\Collab\Revisions::snapshot($id);
                $chk = App\Collab\Save::check($id, $baseVersion, $curVersion, $mine, $before);
                if ($chk['status'] === 'conflict') {
                    $pdo->rollBack();
                    $conflict = ['state' => $chk['state'], 'base' => $baseVersion, 'current' => $curVersion, 'theirs' => App\Collab\Save::lastSaver($id)];
                } elseif ($chk['status'] === 'merged') {
                    $saveKind = 'merge';
                    $tf = App\Collab\Save::toForm($chk['merged'], $form);
                    $form = $tf['form'];
                    $form['content'] = App\Html::forStorage((string) $form['content']);
                    $form['reading_time'] = max(1, (int) ceil(text_word_count((string) $form['content']) / 200));
                    if ((string) $form['subtitle'] === '') {      // generated again from the merged text, as on any save
                        $form['subtitle'] = text_trim_words(trim((string) preg_replace('/\s+/', ' ', strip_tags((string) $form['content']))), 200);
                    }
                    $extraCats = $tf['extraCats'];
                    $creditList = $tf['credits'] !== [] ? $tf['credits'] : $creditList;
                    $form['author_id'] = $tf['primary'] ?: (int) $form['author_id'];
                    $adsOffVal = $tf['adsOff'];
                    // untouched by this person: the newer version's value stays (never written back from a stale form)
                    $kitSave = ($chk['merged']['kit'] ?? '') === ($mine['kit'] ?? '') && ($mine['kit'] ?? '') !== ($before['kit'] ?? '') ? [$kitIn, $kitCorIn] : null;
                    $theirs = App\Collab\Save::lastSaver($id);
                    $mergeNote = ' Your changes were combined with version ' . $theirs['version'] . ' saved by ' . $theirs['name'] . ' at ' . date('H:i', (int) strtotime($theirs['at'] ?: 'now')) . '.';
                }
            }
            if ($conflict === null) {
                if ($editing) {
                    Articles::update($id, $form);
                } else {
                    $id = Articles::create($form);
                    App\Workflow::log((int) $id, 'create', 'draft', 'draft');
                }
                // push choice and live-coverage details are written only when this person changed them (no stale overwrite)
                $pushFree = !$editing || $pushHash($id) === (string) ($_POST['orig_push'] ?? '');
                if (App\Auth::can('push') && !$pushFree && $hashOf($pushPost) !== $hashOf(array_values((array) App\Database::selectOne('SELECT push_option, push_title, push_body FROM articles WHERE id = :i', [':i' => $id])))) {
                    $skipped[] = 'push notification options';
                }
                if (App\Auth::can('push') && $pushFree) {
                    App\Push\Schema::ready();
                    $po = $pushPost[0];
                    App\Database::execute('UPDATE articles SET push_option = :o, push_title = :t, push_body = :b WHERE id = :id', [
                        ':o' => in_array($po, ['default', 'send', 'skip'], true) ? $po : 'default',
                        ':t' => mb_substr(trim(strip_tags($pushPost[1])), 0, 200) ?: null,
                        ':b' => mb_substr(trim(strip_tags($pushPost[2])), 0, 500) ?: null,
                        ':id' => (int) $id,
                    ]);
                }
                Articles::setCategories((int) $id, $extraCats, (int) $form['category_id']);
                Articles::setSchemaType((int) $id, (string) $form['schema_type']);
                // photographer and description of the featured image belong to its Media Library record
                if (App\Auth::can('media') && (isset($_POST['image_photographer']) || isset($_POST['image_description'])) && (string) $form['featured_image'] !== '') {
                    $fm = App\Database::selectOne("SELECT m.id, m.description, md.creator FROM media m LEFT JOIN media_metadata md ON md.media_id = m.id WHERE m.url = :u AND m.status = 'active' LIMIT 1",
                        [':u' => ltrim((string) parse_url((string) $form['featured_image'], PHP_URL_PATH), '/')]);
                    if ($fm !== null) {
                        $ph = trim(mb_substr((string) ($_POST['image_photographer'] ?? ''), 0, 160));
                        $ds = trim(mb_substr((string) ($_POST['image_description'] ?? ''), 0, 2000));
                        if (isset($_POST['image_photographer']) && $ph !== (string) ($fm['creator'] ?? '')) {
                            App\Media::setCreator((int) $fm['id'], $ph);
                        }
                        if (isset($_POST['image_description']) && $ds !== (string) ($fm['description'] ?? '')) {
                            App\Database::execute('UPDATE media SET description = :d, updated_at = NOW() WHERE id = :id', [':d' => $ds !== '' ? strip_tags($ds) : null, ':id' => (int) $fm['id']]);
                        }
                    }
                }
                // no advertisements (also no AdSense Auto ads) on this story
                App\Database::execute('UPDATE articles SET ads_off = :o WHERE id = :id', [':o' => $adsOffVal ? 1 : 0, ':id' => (int) $id]);
                if ($kitSave !== null) {
                    App\ArticleKit\Extras::save((int) $id, $kitSave[0], $kitSave[1], (int) App\Auth::id());   // takeaways, corrections, switches
                }
                $liveFree = !$editing || $liveHash($id) === (string) ($_POST['orig_live'] ?? '');
                if ($form['type'] === 'live_blog' && $livePost !== null && !$liveFree) {
                    $skipped[] = 'live coverage details';
                }
                if ($form['type'] === 'live_blog' && $livePost !== null && $liveFree) {
                    unset($livePost['team'], $livePost['teams']);
                    $liveErrs = App\LiveBlogs::saveMeta((int) $id, $livePost);
                    [, $teamErrs] = App\EditorialTeams::setForBlog((int) $id, $liveTeams ?? []);   // validated before saving (below)
                    $liveErrs = array_merge($liveErrs, $teamErrs);
                    if ($liveErrs !== []) {
                        $_SESSION['_admin_flash_err'] = 'Coverage details not saved: ' . implode(' ', $liveErrs);
                    }
                }
                App\Collab\Credits::save((int) $id, $creditList, (int) $form['author_id'], $meId ?: null);
                if ($assignIn !== null) {
                    App\Collab\Assignments::save((int) $id, $assignIn);
                }
                $newVersion = $editing ? App\Collab\Revisions::commit($id, $before, $saveKind, $baseVersion) : null;
                if (!$editing) {
                    App\Collab\Save::created((int) $id);
                }
                $pdo->commit();
            }
            $storyDone = true;                            // committed, or a conflict that wrote nothing
        } catch (\Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        } finally {
            App\StoryInvalidation::end($storyBefore, $id ? (int) $id : null, $storyDone);
        }
    }
    if ($errors === [] && $conflict !== null) {
        // nothing was written: keep this person's version as a conflict revision and show both sides
        $conflict['rev'] = App\Collab\Revisions::conflict($id, $mine, $baseVersion, $conflict['current'], $conflict['state'] + ['post_kit' => [$kitIn, $kitCorIn], 'theirs_info' => $conflict['theirs']]);
    }
    if ($errors === [] && $conflict === null) {
        // the working copy is now the saved story: remove it (a new story's checkpoints move to the new story)
        if ($editing) {
            App\Collab\Drafts::settle((int) $id, null, $meId);
        } else {
            App\Collab\Drafts::settle(null, $draftKey, $meId, (int) $id);
        }
        if ($resolvedRev > 0) {
            $rr = App\Collab\Revisions::get($resolvedRev);
            if ($rr !== null && (int) $rr['user_id'] === $meId && (int) $rr['article_id'] === (int) $id) {
                App\Collab\Revisions::markResolved($resolvedRev);
                App\Collab\Activity::log((int) $id, 'resolved', 'Conflict #' . $resolvedRev . ' resolved and saved');
            }
        }
        if ($editing && App\Collab\Access::isMember((int) $id)) {
            App\Collab\Assignments::onSave((int) $id);
        }
        if ($saveKind === 'merge') {
            App\Collab\Activity::log((int) $id, 'merge', trim($mergeNote));
        }
        if (!empty($newVersion)) {
            App\Collab\Save::announce((int) $id, (string) $form['title'], (int) $newVersion, $saveKind);
        }

        $msg = ($editing ? 'Changes saved.' : 'Draft created.') . $mergeNote;
        if ($skipped !== []) {
            $_SESSION['_admin_flash_err'] = 'Not saved: your ' . implode(' and ', $skipped) . ', because someone changed them after you opened the story. Check them below and change them again if needed.';
        }
        if ($wfAction !== 'save') {
            try {
                $to  = App\Workflow::apply((int) $id, $wfAction, ['note' => (string) ($_POST['review_note'] ?? ''), 'published_at' => (string) ($_POST['published_at'] ?? '')]);
                $msg = match ($wfAction) {
                    'save_draft' => 'Saved as draft.',
                    'submit'     => 'Sent for review. An editor will approve or return it.',
                    'approve'    => 'Approved. It can now be scheduled or published.',
                    'reject'     => 'Returned to the writer with your note.',
                    'schedule'   => 'Scheduled for ' . date('M j, Y, H:i', (int) App\Workflow::parseLocal((string) $_POST['published_at'])) . ' (' . date_default_timezone_get() . ').',
                    'publish'    => $status === 'published' ? 'Published story updated.' : 'Published. The story is live.',
                    'unpublish'  => 'Unpublished. The story is now a draft and hidden from readers.',
                    'archive'    => 'Archived. The story is hidden from readers.',
                    'restore'    => 'Restored to draft.',
                    default      => 'Saved (' . $to . ').',
                };
            } catch (\RuntimeException $ex) {
                $_SESSION['_admin_flash_err'] = 'Changes were saved, but: ' . $ex->getMessage();
            }
        }
        if ($stripped['tags'] !== [] || $stripped['attributes'] !== []) {
            $msg .= ' The security filter removed: ' . implode(', ', array_merge(array_map(static fn (string $t): string => '<' . $t . '>', $stripped['tags']), $stripped['attributes'])) . '.';
        }
        $_SESSION['_admin_flash'] = $msg;
        redirect(base_url('admin/article-edit.php?id=' . (int) $id));
    }
    $form['content'] = $rawContent;   // validation failed: give the writer back exactly what they typed
}

// An unresolved conflicting save of mine, reopened from the notice (?conflict=revision id)
if ($conflict === null && $editing && isset($_GET['conflict'])) {
    $rv = App\Collab\Revisions::get((int) $_GET['conflict']);
    if ($rv !== null && (int) $rv['article_id'] === $id && (int) $rv['user_id'] === $meId && $rv['kind'] === 'conflict' && $rv['resolved_at'] === null && is_array($rv['state'])) {
        $conflict = ['state' => $rv['state'], 'base' => (int) $rv['base_version'], 'current' => (int) ($rv['state']['theirs_version'] ?? 0),
                     'theirs' => (array) ($rv['state']['theirs_info'] ?? App\Collab\Save::lastSaver($id)), 'rev' => (int) $rv['id']];
    }
}
$openConflicts = $editing ? App\Collab\Revisions::openConflicts($id, $meId) : [];
$adsOffVal = $adsOffVal ?? !empty($article['ads_off']);
$staff     = App\Collab\Assignments::staff();
$staffById = array_column($staff, null, 'id');

$adminTitle  = $form['type'] === 'live_blog' ? ($editing ? 'Edit Live Blog' : 'Create Live Blog') : ($editing ? 'Edit Article' : 'Add New Article');
$adminActive = $form['type'] === 'live_blog' ? ($editing ? 'live-all' : 'live-new') : ($editing ? 'articles' : 'new');
$adminRichText = true;
// The SEO checks support the editor; they never stop it. A failure is recorded (Error Pages → Application errors, with
// its reference) and shown in the SEO panel; the story still opens, saves and publishes.
$seoAudit = [];
if ($editing || ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        $seoAudit = App\SeoAudit::article($form, $editing ? $id : 0);
    } catch (Throwable $e) {
        $ref = App\AppErrors::record($e)['ref'];
        error_log('[seo-audit] article ' . ($editing ? $id : 0) . ' [ref ' . $ref . '] ' . get_class($e) . ': ' . App\AppErrors::redact($e->getMessage()));
        $seoAudit = [['level' => 'warn', 'field' => '', 'msg' => 'The SEO checks could not run this time (error reference ' . $ref . '). The story can still be edited, saved and published; the details are in System → Error Pages → Application errors.']];
    }
}
$seoHost  = (string) parse_url(App\Seo::origin(), PHP_URL_HOST);
$seoUrl   = $form['slug'] !== '' ? App\Seo::canonical(article_url((string) $form['slug'])) : App\Seo::origin() . '/article/…';
require __DIR__ . '/includes/head.php';

?>
<div class="page-head">
  <div><h1><?= e($adminTitle) ?></h1><p><?= $editing ? 'Update the story details below.' : 'Fill in the details to publish a new story.' ?></p></div>
  <a class="btn ghost" href="articles.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to list</a>
</div>

<?php if ($flash !== null): ?><div class="alert alert-success" role="status"><?= e((string) $flash) ?></div><?php endif; ?>
<?php if ($flashErr !== null): ?><div class="alert alert-danger" role="alert"><?= e((string) $flashErr) ?></div><?php endif; ?>
<?php if ($errors !== []): ?>
<div class="alert alert-danger" role="alert">
  <strong>Please fix:</strong>
  <ul style="margin:8px 0 0 20px"><?php foreach ($errors as $err): ?><li><?= e($err) ?></li><?php endforeach; ?></ul>
</div>
<?php endif; ?>

<?php
$tz       = date_default_timezone_get();
$pubVal   = (string) $form['published_at'];
$wfBtn    = static function (string $action, string $icon, string $cls = '', string $confirm = '') use ($wfAllowed, $editing): string {
    if ($editing ? !in_array($action, $wfAllowed, true) : !in_array($action, ['save_draft', 'submit', 'publish', 'schedule'], true) || !in_array($action, $wfAllowed, true)) {
        return '';
    }
    return '<button class="btn' . ($cls !== '' ? ' ' . $cls : '') . '" type="submit" name="wf_action" value="' . $action . '"'
        . ($confirm !== '' ? ' data-confirm="' . e($confirm) . '"' : '') . ($action === 'save_draft' && !$editing ? ' data-save-shortcut' : '')   // Ctrl+S in the editor: a new story is saved as a draft
        . ' data-wf="' . $action . '"><i class="fa-solid ' . $icon . '" aria-hidden="true"></i>'
        . e(App\Workflow::ACTIONS[$action][3]) . '</button>';
};
$history  = $editing ? App\Workflow::history($id, 6) : [];
$siteUrl  = rtrim(App\Seo::origin(), '/') . (($form['type'] ?? '') === 'live_blog' ? '/live/' : '/article/');   // live blogs: /live/{slug}
?>
<?php require __DIR__ . '/includes/collab-ui.php'; /* toolbar, conflict panel, recovery notice (newsroom collaboration) */ ?>
<nav class="ae-jump" aria-label="Editor sections">
  <a href="#sec-basic">Basic info</a><a href="#sec-content">Content</a><a href="#sec-image">Featured image</a><a href="#seoHead">SEO &amp; social</a><a href="#sec-adv">Advanced</a>
  <a href="#sec-pub">Publication</a><a href="#sec-cat">Category &amp; tags</a><a href="#sec-author">Byline</a><a href="#sec-assign">Assignment</a>
</nav>

<form method="post" autocomplete="off" action="article-edit.php<?= $editing ? '?id=' . $id : '' ?>" id="articleForm" novalidate>
  <?= csrf_field() ?>
  <input type="hidden" name="base_version" value="<?= (int) $baseVersion ?>" id="f-base-version">
  <input type="hidden" name="resolved_rev" value="<?= (int) $resolvedRev ?>">
  <?php if (!$editing): ?><input type="hidden" name="draft_key" id="f-draft-key" value="<?= e((string) ($draftKey ?? $issuedKey)) ?>"><?php endif; ?>
  <?php if ($editing): ?>
  <input type="hidden" name="orig_push" value="<?= e(is_string($_POST['orig_push'] ?? null) ? $_POST['orig_push'] : $pushHash($id)) ?>"><input type="hidden" name="orig_live" value="<?= e(is_string($_POST['orig_live'] ?? null) ? $_POST['orig_live'] : $liveHash($id)) ?>">
  <?php endif; ?>
  <div class="ae-grid">

    <!-- Main column -->
    <div class="ae-main">
      <section class="panel ae-sec" id="sec-basic" aria-labelledby="h-basic">
        <h2 class="panel-title" id="h-basic"><i class="fa-solid fa-heading" aria-hidden="true"></i>Basic info</h2>
        <div class="field"><div class="f-head"><label for="f-title">Title <span class="req" aria-hidden="true">*</span></label><span class="char-count" data-count="f-title" data-max="110" data-hard="255" title="Headlines up to about 110 characters display fully in most places"></span></div>
          <input id="f-title" type="text" name="title" maxlength="255" value="<?= e($form['title']) ?>" required aria-describedby="titleHelp">
          <p class="hint" id="titleHelp">Write the headline readers see. Search results show about the first 60 characters.</p></div>
        <div class="field"><div class="f-head"><label for="f-slug">Slug (URL)</label><span class="slug-state" id="slugState" aria-live="polite"></span></div>
          <div class="btn-group" style="flex-wrap:nowrap">
            <input id="f-slug" type="text" name="slug" maxlength="280" value="<?= e($form['slug']) ?>" placeholder="generated from the title" pattern="[a-z0-9]+(-[a-z0-9]+)*" aria-describedby="slugHelp" style="flex:1;min-width:0">
            <button type="button" class="btn ghost" id="slugRegen" title="Generate from the title"><i class="fa-solid fa-rotate" aria-hidden="true"></i><span class="hide-sm">Generate</span></button>
          </div>
          <p class="hint" id="slugHelp">Lowercase letters, numbers and hyphens. <?= $editing && $status === 'published' ? 'Changing it keeps the old address working (301 redirect).' : 'Leave blank to generate it.' ?><br>
            <span class="url-preview"><i class="fa-solid fa-link" aria-hidden="true"></i><span id="slugUrl"><?= e($siteUrl) ?><b><?= e($form['slug'] !== '' ? $form['slug'] : '…') ?></b></span></span></p></div>
        <div class="field"><div class="f-head"><label for="f-subtitle">Summary <small>(shown under the headline)</small></label><span class="char-count" data-count="f-subtitle" data-max="200" data-hard="500"></span></div>
          <textarea id="f-subtitle" name="subtitle" rows="2" maxlength="500" placeholder="Blank = generated from the opening text"><?= e($form['subtitle']) ?></textarea></div>
      </section>

      <section class="panel ae-sec" id="sec-content" aria-labelledby="h-content">
        <h2 class="panel-title" id="h-content"><i class="fa-solid fa-file-lines" aria-hidden="true"></i>Content <span class="req" aria-hidden="true">*</span></h2>
        <label class="sr-only" for="f-content">Story text</label>
        <textarea id="f-content" data-richtext name="content" style="min-height:340px;line-height:1.6"><?= e($form['content']) ?></textarea>
      </section>

      <?php $lv = static fn ($v): string => $v ? date('Y-m-d\\TH:i', (int) strtotime((string) $v)) : '';
        $linkedTeams = $editing ? App\EditorialTeams::forBlog((int) $id) : [];
        $teamIds = isset($liveTeams) ? array_map('intval', $liveTeams) : array_column($linkedTeams, 'id');
        $teamOpts = [];
        foreach (App\EditorialTeams::all() as $t) { if ($t['status'] === 'active' || in_array($t['id'], $teamIds, true)) { $teamOpts[] = $t; } } ?>
      <section class="panel ae-sec" id="sec-live" aria-labelledby="h-live" data-type="live_blog">
        <h2 class="panel-title" id="h-live"><i class="fa-solid fa-tower-broadcast" aria-hidden="true"></i>Live coverage</h2>
        <p class="hint">This story is a live blog because its <strong>Type</strong> (Advanced, below) is “Live Blog”; changing the type turns it back into a normal article with the same address. The text above is the summary at the top of the live blog. Updates are written in <?php if ($editing): ?><a href="live-updates.php?id=<?= (int) $id ?>">Live updates</a> or in the <a href="#lq-h">Quick update</a> box at the bottom of this page<?php else: ?>Live updates, after the first save<?php endif; ?>.</p>
        <div class="field"><label class="f-label-above" for="lv-title">Coverage title</label>
          <input id="lv-title" name="live[title]" maxlength="200" value="<?= e((string) ($live['title'] ?? '')) ?>" placeholder="Live updates (default)" aria-describedby="lv-title-h"><p class="hint" id="lv-title-h">Heading above the updates, e.g. “Election results: live updates”.</p></div>
        <div class="field"><label class="f-label-above" for="lv-desc">Coverage description</label>
          <textarea id="lv-desc" name="live[description]" rows="2" maxlength="500" aria-describedby="lv-desc-h"><?= e((string) ($live['description'] ?? '')) ?></textarea><p class="hint" id="lv-desc-h">One or two sentences shown under the coverage title and used as the description of the LiveBlogPosting structured data.</p></div>
        <div class="row">
          <div class="field"><label class="f-label-above" for="lv-state">Coverage status</label>
            <select id="lv-state" name="live[state]"><?php foreach (App\LiveBlogs::STATES as $k => $l): ?><option value="<?= $k ?>"<?= ($live['state'] ?? 'upcoming') === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select></div>
          <div class="field"><label class="f-label-above" for="lv-order">Default order of updates</label>
            <select id="lv-order" name="live[default_order]"><option value="newest"<?= ($live['default_order'] ?? 'newest') !== 'oldest' ? ' selected' : '' ?>>Newest first</option><option value="oldest"<?= ($live['default_order'] ?? '') === 'oldest' ? ' selected' : '' ?>>Oldest first</option></select></div>
          <div class="field"><label class="f-label-above" for="lv-refresh">Reader refresh (seconds)</label>
            <input id="lv-refresh" type="number" min="10" max="600" name="live[refresh_seconds]" value="<?= e((string) ($live['refresh_seconds'] ?? '')) ?>" placeholder="<?= App\LiveBlogs::settings()['refresh'] ?> (site default)"></div>
        </div>
        <div class="row">
          <div class="field"><label class="f-label-above" for="lv-start">Coverage starts</label><input id="lv-start" type="datetime-local" name="live[coverage_start]" value="<?= e($lv($live['coverage_start'] ?? null)) ?>"></div>
          <div class="field"><label class="f-label-above" for="lv-exp">Expected end</label><input id="lv-exp" type="datetime-local" name="live[coverage_end_expected]" value="<?= e($lv($live['coverage_end_expected'] ?? null)) ?>"></div>
          <div class="field"><label class="f-label-above" for="lv-end">Actual end</label><input id="lv-end" type="datetime-local" name="live[coverage_end]" value="<?= e($lv($live['coverage_end'] ?? null)) ?>" aria-describedby="lv-end-h"><p class="hint" id="lv-end-h">Filled in when the status is set to “Completed”. Coverage never ends by itself, however quiet it is. “Scheduled” coverage goes live at its start time.</p></div>
        </div>
        <div class="row">
          <div class="field"><label class="f-label-above" for="lv-loc">Location</label><input id="lv-loc" name="live[location]" maxlength="120" value="<?= e((string) ($live['location'] ?? '')) ?>" placeholder="e.g. New Delhi"></div>
          <div class="field"><label class="f-label-above" for="lv-lang">Language</label><input id="lv-lang" name="live[language]" maxlength="12" value="<?= e((string) ($live['language'] ?? '')) ?>" placeholder="<?= e(App\Seo::inLanguage()) ?> (site default)"></div>
        </div>
        <div class="field"><label class="f-label-above" for="lv-team">Editorial teams</label>
          <input type="hidden" name="live[teams][]" value="">
          <?php if ($teamOpts === []): ?>
          <p class="ms-empty" id="lv-team">No editorial teams yet.<?= App\Auth::can('live_publish') && !App\Auth::isContributor() ? ' <a href="editorial-teams.php">Create a team</a> (desks, bureaus); reporters on a team can then write on its live blogs.' : ' An editor can create them.' ?></p>
          <?php else: ?>
          <select id="lv-team" name="live[teams][]" multiple size="<?= min(6, max(3, count($teamOpts))) ?>" class="ms-native" data-multiselect data-ms-placeholder="Search teams…" aria-describedby="lv-team-h">
            <?php foreach ($teamOpts as $t): ?><option value="<?= $t['id'] ?>"<?= in_array($t['id'], $teamIds, true) ? ' selected' : '' ?><?= $t['status'] !== 'active' ? ' data-inactive="1"' : '' ?>><?= e($t['name']) ?><?= $t['status'] !== 'active' ? ' (inactive)' : '' ?></option><?php endforeach; ?>
          </select>
          <script src="multiselect.js?v=<?= (int) @filemtime(__DIR__ . '/multiselect.js') ?>" defer></script>
          <p class="hint" id="lv-team-h">The desks covering this story. Their members (reporters and authors) can write updates; the byline and the author stay as set under Authors. <?= App\Auth::can('live_publish') && !App\Auth::isContributor() ? '<a href="editorial-teams.php">Manage teams</a>' : '' ?></p>
          <?php endif; ?></div>
        <div class="field"><label class="f-label-above" for="lv-rel">Related stories (article IDs, comma separated)</label><input id="lv-rel" name="live[related]" value="<?= e((string) ($live['related'] ?? '')) ?>" placeholder="e.g. 45, 61"></div>
        <label style="display:flex;gap:8px;align-items:center;font-weight:500;min-height:32px"><input type="checkbox" name="live[show_badge]" value="1"<?= !empty($live['show_badge']) ? ' checked' : '' ?>> Show the red LIVE label while coverage is live</label>
        <label style="display:flex;gap:8px;align-items:center;font-weight:500;min-height:32px;margin-top:4px"><input type="checkbox" name="live[auto_publish]" value="1"<?= !isset($live['auto_publish']) || !empty($live['auto_publish']) ? ' checked' : '' ?>> Quick updates publish immediately (off: “Save draft” is the default button, for review first)</label>
        <label style="display:flex;gap:8px;align-items:center;font-weight:500;min-height:32px;margin-top:4px"><input type="checkbox" name="live[notify]" value="1"<?= !empty($live['notify']) ? ' checked' : '' ?> aria-describedby="lv-notify-h"> Send a push notification for each important or breaking update</label>
        <p class="hint" id="lv-notify-h">Once per update, linking to its own address (#update-N). Push → Settings decides whether notifications wait for approval. Other updates can be sent one by one from the update list.</p>
      </section>

      <?php /* ============ Featured image (featured-image.js: drag and drop, real upload progress, optimisation, details) ============ */
        $feMedia = $form['featured_image'] !== '' ? App\Database::selectOne("SELECT m.id, m.description, md.creator FROM media m LEFT JOIN media_metadata md ON md.media_id = m.id WHERE m.url = :u AND m.status = 'active' LIMIT 1", [':u' => ltrim((string) parse_url($form['featured_image'], PHP_URL_PATH), '/')]) : null;
        $feDesc = (string) ($_POST['image_description'] ?? ($feMedia['description'] ?? ''));
        $fePhoto = (string) ($_POST['image_photographer'] ?? ($feMedia['creator'] ?? ''));
        $feMax = App\MediaSettings::maxBytes(); $feAvif = App\MediaSettings::on('media_allow_avif'); ?>
      <section class="panel ae-sec" id="sec-image" aria-labelledby="h-image">
        <h2 class="panel-title" id="h-image"><i class="fa-solid fa-image" aria-hidden="true"></i>Featured image</h2>
        <div class="fi" data-featured-image data-crop="16:9" data-hint-from="#f-title" data-max="<?= (int) $feMax ?>" data-max-label="<?= e(App\Media::humanBytes($feMax)) ?>"
             data-types="<?= e('jpg,jpeg,png,gif,webp' . ($feAvif ? ',avif' : '')) ?>" data-can-upload="<?= App\Auth::can('media') ? '1' : '0' ?>">
          <label class="f-label-above" for="fe_image">Image address</label>
          <div class="fi-src">
            <input id="fe_image" type="text" name="featured_image" maxlength="255" value="<?= e($form['featured_image']) ?>" placeholder="https://… or choose from the library or upload" autocomplete="off" aria-describedby="fe-help">
            <button type="button" class="btn media-pick-btn" data-target="#fe_image"><i class="fa-solid fa-images" aria-hidden="true"></i>Media</button>
            <?php if (App\Auth::can('media')): ?><button type="button" class="btn ghost" data-fi-choose><i class="fa-solid fa-upload" aria-hidden="true"></i>Upload</button><?php endif; ?>
            <button type="button" class="btn ghost" data-fi-clear<?= $form['featured_image'] === '' ? ' hidden' : '' ?>><i class="fa-solid fa-xmark" aria-hidden="true"></i>Remove</button>
          </div>
          <p class="hint" id="fe-help"><?= e(strtoupper('jpg, png, gif, webp' . ($feAvif ? ', avif' : ''))) ?> up to <?= e(App\Media::humanBytes($feMax)) ?>. Uploads are cropped to 16:9, optimised to WebP<?= App\MediaSettings::on('media_extra_formats') ? ' with AVIF and JPEG copies' : '' ?>, and saved in the Media Library.</p>
          <?php if (App\Auth::can('media')): ?>
          <div class="fi-drop" data-fi-drop>
            <input type="file" id="fe_file" class="fi-file" accept="<?= e('image/jpeg,image/png,image/gif,image/webp' . ($feAvif ? ',image/avif' : '') . ',.jpg,.jpeg,.png,.gif,.webp' . ($feAvif ? ',.avif' : '')) ?>" data-fi-file aria-describedby="fe-help">
            <label for="fe_file" class="fi-drop-l"><i class="fa-solid fa-cloud-arrow-up" aria-hidden="true"></i><span><b>Drag an image here</b> or <u>choose a file</u></span></label>
          </div>
          <div class="fi-prog" data-fi-progress hidden>
            <ol class="fi-steps" aria-label="Upload stages">
              <?php foreach (['prepare' => 'Preparing', 'upload' => 'Uploading', 'process' => 'Processing', 'optimize' => 'Optimising', 'save' => 'Saving', 'done' => 'Completed'] as $sk => $sl): ?>
              <li data-step="<?= $sk ?>"><?= e($sl) ?></li>
              <?php endforeach; ?>
            </ol>
            <progress max="100" value="0" data-fi-bar aria-label="Upload progress"></progress>
            <div class="fi-prog-row">
              <p class="fi-prog-t" data-fi-text role="status" aria-live="polite"></p>
              <div class="fi-prog-act">
                <button type="button" class="btn ghost sm" data-fi-cancel hidden><i class="fa-solid fa-ban" aria-hidden="true"></i>Cancel</button>
                <button type="button" class="btn sm" data-fi-retry hidden><i class="fa-solid fa-rotate-right" aria-hidden="true"></i>Retry</button>
                <button type="button" class="btn ghost sm" data-fi-dismiss hidden>Dismiss</button>
              </div>
            </div>
          </div>
          <?php endif; ?>
          <div class="fi-view" data-fi-view<?= $form['featured_image'] === '' ? ' hidden' : '' ?>>
            <div class="fi-img media-thumb media-thumb--wide"><img data-fi-img alt="" loading="lazy" decoding="async"<?= $form['featured_image'] !== '' ? ' src="' . e($form['featured_image']) . '"' : '' ?>></div>
            <dl class="fi-facts" data-fi-facts aria-label="Image details"></dl>
          </div>
        </div>
        <div class="fields fi-meta">
          <div class="field span-all"><label for="f-image-alt">Alt text <small>what the photo shows, for people who cannot see it</small></label><input id="f-image-alt" type="text" name="image_alt" maxlength="255" value="<?= e($form['image_alt']) ?>" placeholder="e.g. Virat Kohli celebrates a century at Wankhede Stadium"></div>
          <div class="field span-all"><label for="f-image-caption">Image caption</label><input id="f-image-caption" type="text" name="image_caption" maxlength="255" value="<?= e($form['image_caption']) ?>"></div>
          <div class="field"><label for="f-image-credit">Image credit</label><input id="f-image-credit" type="text" name="image_credit" maxlength="160" value="<?= e($form['image_credit']) ?>" placeholder="e.g. PTI"></div>
          <div class="field"><label for="f-image-photographer">Photographer <small>(Media Library)</small></label><input id="f-image-photographer" type="text" name="image_photographer" maxlength="160" value="<?= e($fePhoto) ?>" placeholder="e.g. Asha Rao"></div>
          <div class="field span-all"><label for="f-image-description">Image description <small>(Media Library, not shown on the story)</small></label><textarea id="f-image-description" name="image_description" rows="2" maxlength="2000" placeholder="Where and when it was taken, who is in it"><?= e($feDesc) ?></textarea></div>
        </div>
        <button type="button" class="btn ghost sm" id="altSuggest"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Suggest alt text and caption</button>
        <script src="featured-image.js?v=<?= (int) @filemtime(__DIR__ . '/featured-image.js') ?>" defer></script>
      </section>

      <?php /* ============ Article experience & engagement (src/ArticleKit; site defaults in Settings → Article Experience) ============ */
        $axFeat = App\ArticleKit\Config::FEATURES; $axOv = $kitX['settings']; $axCanSite = App\Auth::isAdmin(); ?>
      <section class="panel ae-sec" id="sec-kit" aria-labelledby="h-kit">
        <h2 class="panel-title" id="h-kit"><i class="fa-solid fa-book-open-reader" aria-hidden="true"></i>Article experience &amp; engagement</h2>
        <p class="hint">Each part follows the site setting<?= $axCanSite ? ' (<a href="article-experience.php">Settings → Article Experience</a>)' : '' ?> unless you choose On or Off for this story.</p>
        <div class="kit-grid">
          <?php foreach ($axFeat as $fk => [$fl, $fh]): $site = App\ArticleKit\Config::site($fk); $cur = $axOv[$fk] ?? ''; ?>
          <div class="field kit-f"><label class="f-label-above" for="ax-<?= $fk ?>"><?= e($fl) ?></label>
            <select id="ax-<?= $fk ?>" name="ax[<?= $fk ?>]" title="<?= e($fh) ?>"<?= $cur !== '' ? ' class="kit-over"' : '' ?>>
              <option value=""<?= $cur === '' ? ' selected' : '' ?>>Site setting (<?= $site ? 'on' : 'off' ?>)</option>
              <option value="on"<?= $cur === 'on' ? ' selected' : '' ?>>On for this story</option>
              <option value="off"<?= $cur === 'off' ? ' selected' : '' ?>>Off for this story</option>
            </select></div>
          <?php endforeach; ?>
        </div>

        <fieldset class="kit-fs" id="kit-take"><legend>Key takeaways (up to 5)</legend>
          <p class="hint">Short, factual points from the story, shown near the top. Write them yourself or start from a suggestion; suggestions only appear on the website after you tick the check below.</p>
          <ol class="kit-take" data-kit-take>
            <?php $axT = $kitX['takeaways'] ?: ['']; foreach ($axT as $ti => $tv): ?>
            <li class="kit-take-i"><label class="sr-only" for="ax-take-<?= $ti ?>">Takeaway <?= $ti + 1 ?></label><input id="ax-take-<?= $ti ?>" name="ax_take[]" maxlength="220" value="<?= e($tv) ?>">
              <span class="kit-take-b"><button type="button" class="btn sm ghost" data-take="up" aria-label="Move up"><i class="fa-solid fa-arrow-up" aria-hidden="true"></i></button><button type="button" class="btn sm ghost" data-take="down" aria-label="Move down"><i class="fa-solid fa-arrow-down" aria-hidden="true"></i></button><button type="button" class="btn sm ghost danger" data-take="remove" aria-label="Remove this point"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></span></li>
            <?php endforeach; ?>
          </ol>
          <div class="kit-row"><button type="button" class="btn sm ghost" data-take="add"><i class="fa-solid fa-plus" aria-hidden="true"></i>Add point</button>
            <button type="button" class="btn sm ghost" data-take="suggest"><i class="fa-solid fa-wand-magic-sparkles" aria-hidden="true"></i>Suggest from the story</button></div>
          <input type="hidden" name="ax_take_suggested" value="<?= $kitX['takeaways_reviewed'] ? '' : '1' ?>" data-take-suggested>
          <label class="ep-check kit-review" data-take-review<?= $kitX['takeaways_reviewed'] ? ' hidden' : '' ?>><input type="checkbox" name="ax_take_reviewed" value="1"> I checked these points against the story (only then are they shown)</label>
          <div class="kit-prev" aria-live="polite"><p class="kit-prev-h">Preview</p><div data-take-preview></div></div>
        </fieldset>

        <fieldset class="kit-fs" id="kit-ra"><legend>Read Also card</legend>
          <p class="hint">Places a card for another published story between paragraphs. Put the cursor in the story text, choose the story, then insert. The card disappears by itself if that story is unpublished.</p>
          <div class="kit-ra-grid">
            <div class="field"><label class="f-label-above" for="kit-ra-q">Find a story (headline or ID)</label><input id="kit-ra-q" type="search" autocomplete="off" aria-controls="kit-ra-list" aria-describedby="kit-ra-sel"><ul class="kit-ra-list" id="kit-ra-list" role="listbox" aria-label="Stories" hidden></ul><p class="hint" id="kit-ra-sel">No story chosen.</p></div>
            <div class="field"><label class="f-label-above" for="kit-ra-title">Custom headline (optional)</label><input id="kit-ra-title" maxlength="160"></div>
            <div class="field"><label class="f-label-above" for="kit-ra-label">Label (optional, default: its section)</label><input id="kit-ra-label" maxlength="40"></div>
            <label class="ep-check"><input type="checkbox" id="kit-ra-thumb" checked> Show its picture</label>
          </div>
          <div class="kit-row"><button type="button" class="btn sm" data-ra-insert disabled><i class="fa-solid fa-plus" aria-hidden="true"></i>Insert at the cursor</button><code class="kit-code" data-ra-code></code></div>
        </fieldset>

        <fieldset class="kit-fs" id="kit-cor"><legend>Corrections &amp; updates</legend>
          <p class="hint">Shown at the end of the story with their time and editor. A visible entry also updates the story's “Updated” time.</p>
          <div data-cor-list>
          <?php $corRows = $kitCor ?: []; foreach ($corRows as $ci => $c): ?>
            <?php require __DIR__ . '/includes/kit-cor-row.php'; ?>
          <?php endforeach; ?>
          </div>
          <template data-cor-tpl><?php $ci = '__I__'; $c = ['id' => 0, 'kind' => 'update', 'title' => '', 'body' => '', 'occurred_at' => date('Y-m-d H:i:s'), 'editor_id' => (int) App\Auth::id(), 'is_visible' => 1]; require __DIR__ . '/includes/kit-cor-row.php'; ?></template>
          <div class="kit-row"><button type="button" class="btn sm ghost" data-cor-add><i class="fa-solid fa-plus" aria-hidden="true"></i>Add correction or update</button></div>
        </fieldset>

        <fieldset class="kit-fs"><legend>Audio</legend>
          <p class="hint">Without a recording, “Listen to this story” uses the reader's browser voice (marked as a computer voice). A recording replaces it.</p>
          <div style="display:flex;gap:8px;align-items:flex-end;flex-wrap:wrap"><div class="field" style="flex:1 1 260px;margin:0"><label class="f-label-above" for="ax-audio-url">Recorded audio (optional)</label><input id="ax-audio-url" name="ax_audio_url" maxlength="255" value="<?= e((string) $kitX['audio_url']) ?>" placeholder="https://…/story.mp3 or /assets/uploads/…mp3"></div></div>
        </fieldset>

        <fieldset class="kit-fs"><legend>Advertisements on this story</legend>
          <p class="hint">“No ads on this story” (Publish panel) removes every ad. Here you can switch off single places.<?= App\ArticleKit\Config::siteAdsOff() ? ' Already off for every story: ' . e(implode(', ', array_map(static fn ($p) => App\Ads::PLACEMENTS[$p][1] ?? $p, App\ArticleKit\Config::siteAdsOff()))) . '.' : '' ?></p>
          <div class="kit-ads"><?php foreach (App\ArticleKit\Config::AD_PLACEMENTS as $pl): ?><label class="ep-check"><input type="checkbox" name="ax_ads_off[]" value="<?= e($pl) ?>"<?= in_array($pl, $kitX['ads_off'], true) ? ' checked' : '' ?>> No ad: <?= e(App\Ads::PLACEMENTS[$pl][1] ?? $pl) ?></label><?php endforeach; ?></div>
        </fieldset>
        <p class="kit-row"><button class="btn ghost" type="submit" name="wf_action" value="preview" formtarget="_blank" formnovalidate><i class="fa-solid fa-eye" aria-hidden="true"></i>Preview the article experience</button>
          <span class="hint">Opens the story with your unsaved changes; ads are shown as labelled boxes, no view is counted.</span></p>
      </section>

      <section class="panel ae-sec seo-box" aria-labelledby="seoHead">
        <div class="seo-box-head">
          <h2 class="panel-title" id="seoHead"><i class="fa-solid fa-magnifying-glass-chart" aria-hidden="true"></i>Search &amp; social</h2>
          <p class="hint">Leave fields blank to generate them from the headline, summary and featured image.</p>
        </div>

        <?php if ($seoAudit !== []): $lvIcon = ['error' => 'fa-circle-xmark', 'warn' => 'fa-triangle-exclamation', 'info' => 'fa-circle-info']; ?>
        <ul class="seo-checks" aria-label="SEO checks">
          <?php foreach ($seoAudit as $c): ?><li class="sc-<?= e($c['level']) ?>"><i class="fa-solid <?= $lvIcon[$c['level']] ?>" aria-hidden="true"></i><span><?= e($c['msg']) ?></span></li><?php endforeach; ?>
        </ul>
        <?php elseif ($editing): ?>
        <p class="seo-ok"><i class="fa-solid fa-circle-check" aria-hidden="true"></i>No SEO problems found in the saved version.</p>
        <?php endif; ?>

        <div class="tabs" role="tablist" aria-label="SEO sections">
          <button type="button" role="tab" aria-selected="true" aria-controls="seoBasic" id="tBasic">Search</button>
          <button type="button" role="tab" aria-selected="false" aria-controls="seoSocial" id="tSocial">Social</button>
          <button type="button" role="tab" aria-selected="false" aria-controls="seoAdv" id="tAdv">Indexing</button>
        </div>

        <div class="seo-pane form-stack" id="seoBasic" role="tabpanel" aria-labelledby="tBasic">
          <div class="field"><div class="f-head"><label for="f-meta-title">SEO title</label><span class="char-count" data-count="f-meta-title" data-max="<?= App\Seo::TITLE_MAX ?>"></span></div>
            <input id="f-meta-title" type="text" name="meta_title" maxlength="200" value="<?= e($form['meta_title']) ?>" placeholder="Headline is used when blank"></div>
          <div class="field"><div class="f-head"><label for="f-meta-desc">Meta description</label><span class="char-count" data-count="f-meta-desc" data-max="<?= App\Seo::DESC_MAX ?>"></span></div>
            <textarea id="f-meta-desc" name="meta_desc" maxlength="300" rows="3" placeholder="Summary or opening text is used when blank"><?= e($form['meta_desc']) ?></textarea></div>
          <div class="field"><label for="f-focus-keyword">Focus phrase <small>(editorial aid only — not published)</small></label>
            <input id="f-focus-keyword" type="text" name="focus_keyword" maxlength="100" value="<?= e($form['focus_keyword']) ?>" placeholder="e.g. India vs New Zealand ODI"></div>
          <div class="seo-previews">
            <div class="sp sp-google">
              <div class="sp-label">Google · desktop</div>
              <div class="sp-g"><div class="sp-site"><span class="sp-fav"><?= e(mb_strtoupper(mb_substr(App\Seo::siteName(), 0, 1))) ?></span><span><b><?= e(App\Seo::siteName()) ?></b><small><?= e($seoUrl) ?></small></span></div>
                <div class="sp-gt" data-pv="title"></div><div class="sp-gd" data-pv="desc"></div></div>
            </div>
            <div class="sp sp-google sp-mobile">
              <div class="sp-label">Google · mobile</div>
              <div class="sp-g"><div class="sp-site"><span class="sp-fav"><?= e(mb_strtoupper(mb_substr(App\Seo::siteName(), 0, 1))) ?></span><span><b><?= e(App\Seo::siteName()) ?></b><small><?= e($seoHost) ?></small></span></div>
                <div class="sp-gt" data-pv="title"></div><div class="sp-gd" data-pv="desc"></div></div>
            </div>
          </div>
        </div>

        <div class="seo-pane form-stack" id="seoSocial" role="tabpanel" aria-labelledby="tSocial" hidden>
          <div class="row">
            <div class="field"><label for="f-og-title">Facebook / WhatsApp title</label><input id="f-og-title" type="text" name="og_title" maxlength="200" value="<?= e($form['og_title']) ?>" placeholder="SEO title is used when blank"></div>
            <div class="field"><label for="f-tw-title">X title</label><input id="f-tw-title" type="text" name="twitter_title" maxlength="200" value="<?= e($form['twitter_title']) ?>" placeholder="Facebook title is used when blank"></div>
          </div>
          <div class="row">
            <div class="field"><label for="f-og-desc">Facebook / WhatsApp description</label><textarea id="f-og-desc" name="og_desc" maxlength="300" rows="2" placeholder="Meta description is used when blank"><?= e($form['og_desc']) ?></textarea></div>
            <div class="field"><label for="f-tw-desc">X description</label><textarea id="f-tw-desc" name="twitter_desc" maxlength="300" rows="2" placeholder="Facebook description is used when blank"><?= e($form['twitter_desc']) ?></textarea></div>
          </div>
          <div class="row">
            <div class="field"><label for="og_image">Social image <small>(1200×630 recommended)</small></label>
              <div class="btn-group" style="flex-wrap:nowrap"><input id="og_image" type="text" name="og_image" maxlength="255" value="<?= e($form['og_image']) ?>" placeholder="Featured image is used when blank" style="flex:1;min-width:0">
                <button type="button" class="btn ghost media-pick-btn" data-target="#og_image" title="Choose from media" aria-label="Choose from media"><i class="fa-solid fa-images" aria-hidden="true"></i></button></div></div>
            <div class="field"><label for="tw_image">X image</label>
              <div class="btn-group" style="flex-wrap:nowrap"><input id="tw_image" type="text" name="twitter_image" maxlength="255" value="<?= e($form['twitter_image']) ?>" placeholder="Social image is used when blank" style="flex:1;min-width:0">
                <button type="button" class="btn ghost media-pick-btn" data-target="#tw_image" title="Choose from media" aria-label="Choose from media"><i class="fa-solid fa-images" aria-hidden="true"></i></button></div></div>
          </div>
          <div class="seo-previews">
            <div class="sp"><div class="sp-label">Facebook</div>
              <div class="sp-fb"><div class="sp-img" data-pv="img"></div><div class="sp-fb-tx"><small><?= e(strtoupper($seoHost)) ?></small><b data-pv="ogtitle"></b><span data-pv="ogdesc"></span></div></div></div>
            <div class="sp"><div class="sp-label">WhatsApp</div>
              <div class="sp-wa"><div class="sp-img" data-pv="img"></div><div class="sp-wa-tx"><b data-pv="ogtitle"></b><span data-pv="ogdesc"></span><small><?= e($seoHost) ?></small></div></div></div>
            <div class="sp"><div class="sp-label">X</div>
              <div class="sp-x"><div class="sp-img" data-pv="twimg"></div><div class="sp-x-tx"><b data-pv="twtitle"></b><small>From <?= e($seoHost) ?></small></div></div></div>
          </div>
        </div>

        <div class="seo-pane form-stack" id="seoAdv" role="tabpanel" aria-labelledby="tAdv" hidden>
          <div class="field"><label for="f-robots">Search engines</label>
            <select id="f-robots" name="robots">
              <option value=""<?= $form['robots'] !== 'noindex' ? ' selected' : '' ?>>Index this story (default)</option>
              <option value="noindex"<?= $form['robots'] === 'noindex' ? ' selected' : '' ?>>Do not index (noindex) — also removed from sitemaps</option>
            </select></div>
          <div class="field"><label for="f-schema">Structured data type</label>
            <select id="f-schema" name="schema_type" aria-describedby="schemaHelp"><?php foreach (App\Articles::SCHEMA_TYPES as $k => $l): ?><option value="<?= e($k) ?>"<?= $form['schema_type'] === $k ? ' selected' : '' ?>><?= e($l) ?></option><?php endforeach; ?></select>
            <p class="hint" id="schemaHelp">Choose what the story really is. Live blogs always use LiveBlogPosting.<?php if ($editing && ($form['status'] ?? '') === 'published'): ?> <a href="seo-schema.php?url=<?= e(rawurlencode('/article/' . (string) $form['slug'])) ?>">Preview and validate its structured data</a>.<?php endif; ?></p></div>
          <div class="field"><label for="f-canonical">Canonical URL <small>(only for republished / syndicated stories)</small></label>
            <input id="f-canonical" type="url" name="canonical_url" maxlength="255" value="<?= e($form['canonical_url']) ?>" placeholder="<?= e($seoUrl) ?>" aria-describedby="canonHelp">
            <p class="hint" id="canonHelp">Blank = this page is canonical: <code><?= e($seoUrl) ?></code></p></div>
          <?php if ($editing): ?>
          <dl class="seo-facts">
            <dt>Permanent URL</dt><dd><a href="<?= e(article_url((string) $article['slug'])) ?>" target="_blank" rel="noopener"><?= e(article_url((string) $article['slug'])) ?></a></dd>
            <dt>First published</dt><dd><?= !empty($article['published_at']) ? e(App\Seo::iso((string) $article['published_at']) ?? '') : '—' ?></dd>
            <dt>Last editorial update</dt><dd><?= !empty($article['modified_at']) ? e(App\Seo::iso((string) $article['modified_at']) ?? '') : '—' ?> <small class="muted">(changes to text, headline, image, category or author only)</small></dd>
          </dl>
          <?php endif; ?>
        </div>
      </section>

      <section class="panel ae-sec" id="sec-adv" aria-labelledby="h-adv">
        <h2 class="panel-title" id="h-adv"><i class="fa-solid fa-sliders" aria-hidden="true"></i>Advanced</h2>
        <div class="row">
        <div class="field"><label class="f-label-above" for="articleType">Type</label>
          <select name="type" id="articleType">
            <?php foreach (['article' => 'Article', 'video' => 'Video', 'photo' => 'Photo', 'web_story' => 'Web Story', 'live_blog' => 'Live Blog'] as $v => $l): ?>
            <option value="<?= e($v) ?>"<?= $form['type'] === $v ? ' selected' : '' ?>><?= e($l) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="field"><label class="f-label-above" for="f-source">Source <small>(agency or outlet the facts come from; shown under the story)</small></label><input id="f-source" type="text" name="source" maxlength="120" value="<?= e($form['source']) ?>" placeholder="e.g. PTI, Reuters, staff reporting"></div>
        </div>
        <div style="margin-bottom:12px" data-type="video"><label class="f-label-above" for="f-video-url">Video URL</label><input id="f-video-url" type="url" name="video_url" maxlength="255" value="<?= e($form['video_url']) ?>" placeholder="https://youtube.com/watch?v=…"></div>
      </section>
    </div>

    <!-- Sidebar -->
    <div class="ae-side">
      <section class="panel ae-sec ae-pub" id="sec-pub" aria-labelledby="h-pub">
        <h2 class="panel-title side-title" id="h-pub">Publication</h2>
        <dl class="pub-facts">
          <dt>Status</dt><dd><?= App\Workflow::pill($status) ?></dd>
          <?php if ($editing && !empty($article['published_at'])): ?><dt><?= $status === 'scheduled' ? 'Goes live' : 'Published' ?></dt><dd><?= e(date('M j, Y, H:i', strtotime((string) $article['published_at']))) ?></dd><?php endif; ?>
          <?php if ($editing && !empty($article['modified_at']) && $status === 'published'): ?><dt>Updated</dt><dd><?= e(date('M j, Y, H:i', strtotime((string) $article['modified_at']))) ?></dd><?php endif; ?>
        </dl>
        <?php if ($editing && in_array($status, ['rejected', 'approved'], true) && !empty($article['review_note'])): ?>
        <div class="review-note"><strong>Editor's note</strong><p><?= nl2br(e((string) $article['review_note'])) ?></p></div>
        <?php endif; ?>
        <div class="field"><label for="f-published-at">Publish date and time</label>
          <input id="f-published-at" type="datetime-local" step="60" name="published_at" value="<?= e($pubVal !== '' ? substr($pubVal, 0, 16) : '') ?>" aria-describedby="tzHelp">
          <p class="hint" id="tzHelp">Time zone: <?= e($tz) ?> (UTC<?= e(date('P')) ?>). Needed for Schedule; blank = when published.</p></div>
        <fieldset class="flags"><legend class="sr-only">Placement</legend>
          <label class="check"><input type="checkbox" name="is_featured" value="1"<?= $form['is_featured'] ? ' checked' : '' ?>> Featured (hero)</label>
          <label class="check"><input type="checkbox" name="is_trending" value="1"<?= $form['is_trending'] ? ' checked' : '' ?>> Trending</label>
          <label class="check"><input type="checkbox" name="is_breaking" value="1"<?= $form['is_breaking'] ? ' checked' : '' ?>> Breaking news</label>
          <label class="check"><input type="checkbox" name="ads_off" value="1"<?= $adsOffVal ? ' checked' : '' ?>> No ads on this story</label>
        </fieldset>
        <?php if ($askDuplicate): ?><label class="check" style="color:var(--warning)"><input type="checkbox" name="confirm_duplicate" value="1"> This is a separate story</label><?php endif; ?>
        <?php if (in_array('reject', $wfAllowed, true) && $editing): ?>
        <div class="field reject-box" id="rejectBox" hidden><label for="f-review-note">What should change? <span class="req" aria-hidden="true">*</span></label>
          <textarea id="f-review-note" name="review_note" rows="3" maxlength="2000" placeholder="What should the writer change?"></textarea></div>
        <?php endif; ?>
        <div class="pub-actions">
          <?php if ($editing && $canEditStory): ?><button class="btn ghost" type="submit" name="wf_action" value="save" data-wf="save" data-save-shortcut><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i><?= $status === 'published' ? 'Update' : 'Save' ?></button><?php endif; ?>
          <?= $status !== 'draft' || !$editing ? $wfBtn('save_draft', 'fa-file-pen', 'ghost', in_array($status, ['published', 'scheduled'], true) ? 'Move this story back to draft? It will be hidden from readers.' : '') : '' ?>
          <button class="btn ghost" type="submit" name="wf_action" value="preview" formtarget="_blank" formnovalidate data-wf="preview"><i class="fa-solid fa-eye" aria-hidden="true"></i>Preview</button>
          <?= $wfBtn('submit', 'fa-paper-plane') ?>
          <?= $wfBtn('approve', 'fa-check') ?>
          <?= $wfBtn('reject', 'fa-xmark', 'ghost danger') ?>
          <?= $wfBtn('schedule', 'fa-calendar-check', 'ghost') ?>
          <?= $status === 'published' ? '' : $wfBtn('publish', 'fa-globe', '', 'Publish this story now? It will be visible to readers immediately.') ?>
          <?= $wfBtn('unpublish', 'fa-eye-slash', 'ghost', 'Unpublish this story? Readers will no longer see it.') ?>
          <?= $wfBtn('archive', 'fa-box-archive', 'ghost', 'Archive this story? It will be removed from the site.') ?>
          <?= $wfBtn('restore', 'fa-rotate-left', 'ghost') ?>
        </div>
        <?php if ($history !== []): ?>
        <details class="wf-history"><summary>History</summary>
          <ol><?php foreach ($history as $h): ?><li><b><?= e(App\Workflow::ACTIONS[$h['action']][3] ?? ucfirst(str_replace('_', ' ', (string) $h['action']))) ?></b> <span><?= e((string) ($h['user_name'] ?? 'System')) ?> &middot; <?= e(date('M j, H:i', strtotime((string) $h['created_at']))) ?></span><?php if (!empty($h['note'])): ?><q><?= e((string) $h['note']) ?></q><?php endif; ?></li><?php endforeach; ?></ol>
        </details>
        <?php endif; ?>
      </section>

      <?php if (App\Auth::can('push')):
          App\Push\Schema::ready();
          $pushRow = $editing ? App\Database::selectOne('SELECT push_option, push_title, push_body, push_sent_at FROM articles WHERE id = :i', [':i' => $id]) : null;
          $pushOpt = (string) ($_POST['push_option'] ?? ($pushRow['push_option'] ?? 'default'));
          $pushN = $editing ? App\Push\Notifications::ofArticle((int) $id) : null;
          $pushMode = App\Push\Config::mode();
          $pushDefault = !App\Push\Config::enabled() ? 'push notifications are off' : ['all' => 'sent for every new story', 'breaking' => 'sent only when marked Breaking', 'off' => 'not sent automatically'][$pushMode]; ?>
      <section class="panel ae-sec" id="sec-push" aria-labelledby="h-push">
        <h2 class="panel-title side-title" id="h-push"><i class="fa-solid fa-bell" aria-hidden="true"></i>Push notification</h2>
        <?php if ($pushN !== null): ?>
        <p class="hint"><?= App\Push\Notifications::STATUSES[$pushN['status']] ?? e($pushN['status']) ?> · <a href="push-history.php?id=<?= $pushN['id'] ?>">#<?= $pushN['id'] ?></a><?= $pushN['total'] ? ' · ' . number_format($pushN['delivered']) . ' of ' . number_format($pushN['total']) . ' accepted' : '' ?>. A story is announced once.</p>
        <?php elseif (!empty($pushRow['push_sent_at'])): ?>
        <p class="hint">Already announced <?= e(date('M j, H:i', strtotime((string) $pushRow['push_sent_at']))) ?>.</p>
        <?php else: ?>
        <p class="hint"><?= $status === 'published' ? 'Not announced. It was published without a notification; use “Compose for this story” to send one.' : ($status === 'scheduled' ? 'Not sent yet. It is sent when the story goes live on schedule.' : 'Not sent yet. Sent when the story is published; drafts are never sent.') ?><?= App\Push\Config::bool('push_require_approval') ? ' Needs approval in Push → History.' : '' ?></p>
        <?php endif; ?>
        <div class="field"><label for="f-push-opt">When this story is published</label>
          <select id="f-push-opt" name="push_option">
            <option value="default"<?= $pushOpt === 'default' ? ' selected' : '' ?>>Site setting (<?= e($pushDefault) ?>)</option>
            <option value="send"<?= $pushOpt === 'send' ? ' selected' : '' ?>>Send a notification</option>
            <option value="skip"<?= $pushOpt === 'skip' ? ' selected' : '' ?>>Do not send</option>
          </select></div>
        <details class="push-custom"<?= !empty($pushRow['push_title']) || !empty($pushRow['push_body']) ? ' open' : '' ?>><summary>Custom notification text</summary>
          <div class="field"><label for="f-push-title">Title</label><input id="f-push-title" name="push_title" maxlength="200" value="<?= e((string) ($_POST['push_title'] ?? ($pushRow['push_title'] ?? ''))) ?>" placeholder="From the template (category name)"></div>
          <div class="field"><label for="f-push-body">Message</label><textarea id="f-push-body" name="push_body" rows="2" maxlength="500" placeholder="From the template (headline)"><?= e((string) ($_POST['push_body'] ?? ($pushRow['push_body'] ?? ''))) ?></textarea></div>
          <p class="hint">Placeholders such as {article_title} work here. Empty: the template's text.</p>
        </details>
        <?php if ($editing && $status === 'published'): ?><a class="btn sm ghost" href="push-compose.php?article=<?= (int) $id ?>"><i class="fa-solid fa-paper-plane" aria-hidden="true"></i>Compose for this story</a><?php endif; ?>
      </section>
      <?php endif; ?>

      <section class="panel ae-sec an-side" id="sec-analyzer" aria-labelledby="h-an">
        <h2 class="panel-title side-title" id="h-an"><i class="fa-solid fa-magnifying-glass-chart" aria-hidden="true"></i>SEO analysis</h2>
        <p class="hint">Checks the unsaved text as you write, rendered by the same SEO engine as the published page. Target keyword: the “Focus phrase” field.</p>
        <div id="anLive" aria-live="off"><p class="hint">Start writing to see the analysis.</p></div>
        <p class="hint" id="anLiveStatus" role="status" aria-live="polite"></p>
        <div class="btn-group"><button type="button" class="btn sm ghost" id="anLiveRun"><i class="fa-solid fa-rotate" aria-hidden="true"></i>Analyse now</button>
        <?php if ($editing && App\Auth::can('seo')): ?><a class="btn sm ghost" href="seo-analyzer.php?article=<?= (int) $id ?>">Full report</a><?php endif; ?></div>
      </section>

      <section class="panel ae-sec" id="sec-cat" aria-labelledby="h-cat">
        <h2 class="panel-title side-title" id="h-cat">Category &amp; tags</h2>
        <div style="margin-bottom:12px"><span class="f-label-above" id="catLbl">Category * <span style="font-weight:400;color:var(--muted)">&mdash; जितनी चाहें चुनें</span></span>
          <input type="hidden" name="category_id" id="catMain" value="<?= (int) $form['category_id'] ?>">
          <div class="cat-pick" id="catPick" role="group" aria-labelledby="catLbl">
            <?php foreach ($categories as $c): $cid = (int) $c['id']; $on = $cid === (int) $form['category_id'] || in_array($cid, $extraCats, true); ?>
            <span class="cat-chip<?= $on ? ' on' : '' ?><?= $cid === (int) $form['category_id'] ? ' main' : '' ?>" data-id="<?= $cid ?>">
              <label><input type="checkbox" name="categories[]" value="<?= $cid ?>"<?= $on ? ' checked' : '' ?>><span class="cat-name"><?= e(($c['parent_id'] ? '— ' : '') . $c['name']) ?></span></label>
              <button type="button" class="cat-star" title="मुख्य श्रेणी बनाएँ" aria-label="<?= e('Main category: ' . $c['name']) ?>" aria-pressed="<?= $cid === (int) $form['category_id'] ? 'true' : 'false' ?>"><i class="fa-solid fa-star" aria-hidden="true"></i></button>
            </span>
            <?php endforeach; ?>
          </div>
          <small style="display:block;margin-top:8px;color:var(--muted);font-size:var(--fs-xs)">पहली चुनी गई श्रेणी <b><i class="fa-solid fa-star" aria-hidden="true"></i> मुख्य</b> होती है (URL और बैज इसी से)। किसी और को मुख्य बनाना हो तो उसके <i class="fa-solid fa-star" aria-hidden="true"></i> पर क्लिक करें। बाकी चुनी गई श्रेणियों के पेज पर भी खबर दिखेगी।</small>
        </div>
        <div style="margin-bottom:12px">
          <label class="f-label-above" for="artTags">Tags <span style="font-weight:400;color:var(--muted)">&mdash; comma separated</span></label>
          <input id="artTags" type="text" name="meta_keywords" maxlength="255" value="<?= e($form['meta_keywords']) ?>" placeholder="e.g. cricket, world cup, india" autocomplete="off">
          <div id="artTagSuggest" style="display:none;flex-wrap:wrap;gap:8px;margin-top:8px"></div>
          <div id="artTagsChips" class="tag-chips"></div>
          <small style="display:block;margin-top:4px;color:var(--muted);font-size:var(--fs-xs)">Story page par <b>#tags</b> ban kar dikhenge (+ SEO keywords). Blank = auto from title.</small>
        </div>
      </section>

      <?php require __DIR__ . '/includes/collab-side.php'; /* byline & credits, assignment, team, contributions */ ?>
    </div>
  </div>
</form>
<?php if ($editing && $form['type'] === 'live_blog' && App\Auth::can('live')): require_once __DIR__ . '/includes/live-ui.php'; ?>
<section class="panel panel-narrow" id="sec-quick" aria-labelledby="lq-h" style="margin-top:16px">
  <div class="panel-head"><h2 class="panel-title" id="lq-h"><i class="fa-solid fa-bolt" aria-hidden="true"></i>Quick update</h2>
    <a class="btn sm ghost" style="margin-left:auto" href="live-updates.php?id=<?= (int) $id ?>"><i class="fa-solid fa-list" aria-hidden="true"></i>All updates (<span data-lu-published><?= App\LiveBlogs::countPublished((int) $id) ?></span> published)</a></div>
  <div class="panel-body"><?= lu_quick_form((int) $id, $live, App\Auth::can('live_publish')) ?></div>
</section>
<script src="live-admin.js?v=<?= (int) @filemtime(__DIR__ . '/live-admin.js') ?>" defer></script>
<?php endif; ?>
<script>
/* Search & social previews + tabs + character counters (display only; values are generated server-side too). */
(function(){
  var $ = function(id){ return document.getElementById(id); };
  var site = <?= json_encode(App\Seo::siteName()) ?>, fallbackImg = <?= json_encode((App\Seo::defaultImage())['url']) ?>;
  function plain(s){ var d = document.createElement('div'); d.innerHTML = s || ''; return (d.textContent || '').replace(/\s+/g, ' ').trim(); }
  function cut(s, n){ if (s.length <= n) return s; s = s.slice(0, n - 1); var i = s.lastIndexOf(' '); return (i > n * 0.6 ? s.slice(0, i) : s).replace(/[ ,;:.\-–—]+$/, '') + '…'; }
  function bodyText(){ var ta = $('f-content'); return plain(ta && ta.ridhuGetHtml ? ta.ridhuGetHtml() : (ta || {}).value); }
  function val(id){ var el = $(id); return el ? el.value.trim() : ''; }
  function imgUrl(v){ return v ? (/^https?:/.test(v) ? v : '/' + v.replace(/^\//, '')) : ''; }
  function render(){
    var head = val('f-title'), t = val('f-meta-title') || head, d = val('f-meta-desc') || bodyText();
    var title = (t.toLowerCase().indexOf(site.toLowerCase()) >= 0 ? t : t + ' — ' + site) || site, desc = cut(d, 160);
    var ogt = val('f-og-title') || t, ogd = cut(val('f-og-desc') || d, 160), twt = val('f-tw-title') || ogt;
    var img = imgUrl(val('og_image') || val('fe_image')) || fallbackImg, twi = imgUrl(val('tw_image')) || img;
    document.querySelectorAll('[data-pv=title]').forEach(function(e){ e.textContent = cut(title, 70); });
    document.querySelectorAll('[data-pv=desc]').forEach(function(e){ e.textContent = desc || 'No description yet.'; });
    document.querySelectorAll('[data-pv=ogtitle]').forEach(function(e){ e.textContent = cut(ogt, 90); });
    document.querySelectorAll('[data-pv=ogdesc]').forEach(function(e){ e.textContent = cut(ogd, 110); });
    document.querySelectorAll('[data-pv=twtitle]').forEach(function(e){ e.textContent = cut(twt, 70); });
    document.querySelectorAll('[data-pv=img]').forEach(function(e){ e.style.backgroundImage = 'url("' + img.replace(/"/g, '%22') + '")'; });
    document.querySelectorAll('[data-pv=twimg]').forEach(function(e){ e.style.backgroundImage = 'url("' + twi.replace(/"/g, '%22') + '")'; });
    document.querySelectorAll('[data-count]').forEach(function(c){
      var el = $(c.dataset.count), n = el ? el.value.length : 0, max = +c.dataset.max;
      c.textContent = n + ' / ' + max; c.classList.toggle('over', n > max);
    });
  }
  ['f-title','f-meta-title','f-meta-desc','f-og-title','f-og-desc','f-tw-title','f-tw-desc','og_image','tw_image','fe_image'].forEach(function(id){ var el = $(id); if (el) el.addEventListener('input', render); });
  setInterval(render, 2500);   // picks up editor text changes without hooking the editor
  render();
  var tabs = [].slice.call(document.querySelectorAll('.seo-box [role=tab]'));
  tabs.forEach(function(t){ t.addEventListener('click', function(){
    tabs.forEach(function(x){ var on = x === t; x.setAttribute('aria-selected', on ? 'true' : 'false'); $(x.getAttribute('aria-controls')).hidden = !on; });
  }); });
})();
</script>
<script>
/* One category list: tick categories; the first ticked is the main one (★). */
(function(){
  var box = document.getElementById('catPick'), main = document.getElementById('catMain');
  if(!box || !main) return;
  var chips = [].slice.call(box.querySelectorAll('.cat-chip'));
  function paint(){
    chips.forEach(function(c){
      var on = c.querySelector('input').checked;
      c.classList.toggle('on', on);
      c.classList.toggle('main', on && c.dataset.id === main.value);
      c.querySelector('.cat-star').setAttribute('aria-pressed', on && c.dataset.id === main.value ? 'true' : 'false');
    });
  }
  function firstOn(){ var c = chips.filter(function(c){ return c.querySelector('input').checked; })[0]; return c ? c.dataset.id : ''; }
  // the checkbox toggles natively (click on the chip text, or Space when focused); the star sets the main category
  box.addEventListener('change', function(e){
    var cb = e.target, chip = cb.closest && cb.closest('.cat-chip');
    if(!chip || cb.type !== 'checkbox') return;
    if(cb.checked && !box.querySelector('.cat-chip.main')) main.value = chip.dataset.id;
    if(!cb.checked && main.value === chip.dataset.id) main.value = firstOn();
    paint();
  });
  document.addEventListener('ridhu-restored', paint);   // a recovered working copy set the boxes and the main category
  box.addEventListener('click', function(e){
    var star = e.target.closest('.cat-star'), chip = star && star.closest('.cat-chip');
    if(!chip) return;
    chip.querySelector('input').checked = true; main.value = chip.dataset.id;
    paint();
  });
  var form = box.closest('form');
  if(form) form.addEventListener('submit', function(e){
    if(!main.value){ e.preventDefault(); alert('कम से कम एक श्रेणी चुनें।'); box.scrollIntoView({block:'center'}); }
  });
  paint();
})();
/* Auto-fill SEO (meta title, description, tags, image caption, dateline) when the writer leaves the
   Content box or the Title. Only empty fields — or ones filled here earlier — change. */
(function(){
  var form = document.querySelector('input[name="title"]') && document.querySelector('input[name="title"]').form;
  if(!form) return;
  var fields = ['meta_title','meta_desc','meta_keywords','image_caption','source'].map(function(n){ return form.querySelector('[name="'+n+'"]'); }).filter(Boolean);
  var auto = {}, filling = false;
  fields.forEach(function(f){
    auto[f.name] = f.value.trim() === '';
    f.addEventListener('input', function(){ if(!filling) auto[f.name] = f.value.trim() === ''; });
  });
  function fill(){
    var title = form.querySelector('[name="title"]').value.trim();
    var content = form.querySelector('[name="content"]').value;
    if(title === '' && content.trim() === '') return;
    var fd = new FormData();
    fd.append('title', title); fd.append('content', content);
    fd.append('category_id', (form.querySelector('[name="category_id"]') || {}).value || '');
    fetch('seo-preview.php', {method:'POST', body:fd, credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(d){
        filling = true;
        fields.forEach(function(f){
          if(auto[f.name] && d[f.name]){ f.value = d[f.name]; f.dispatchEvent(new Event('input', {bubbles:true})); }
        });
        filling = false;
      }).catch(function(){ filling = false; });
  }
  var content = form.querySelector('[name="content"]');
  if(content) content.addEventListener('richtext-blur', fill);
  form.querySelector('[name="title"]').addEventListener('blur', fill);
})();
/* Auto-fill the slug from the title as soon as the title field loses focus.
   A slug typed by hand is never overwritten. */
(function(){
  var title = document.querySelector('input[name="title"]'), slug = document.querySelector('input[name="slug"]');
  if(!title || !slug) return;
  var auto = slug.value.trim() === '';
  slug.addEventListener('input', function(){ auto = slug.value.trim() === ''; });
  function fill(){
    var t = title.value.trim();
    if(!auto || t === '') return;
    fetch('slug.php?id=<?= (int) $id ?>&title=' + encodeURIComponent(t), {credentials:'same-origin'})
      .then(function(r){ return r.json(); })
      .then(function(d){ if(auto && d && d.slug){ slug.value = d.slug; } })
      .catch(function(){});
  }
  title.addEventListener('blur', fill);
  title.addEventListener('change', fill);
})();
(function(){
  var inp = document.getElementById('artTags'), box = document.getElementById('artTagsChips');
  if(!inp || !box) return;
  function tags(){ return inp.value.split(',').map(function(s){return s.trim();}).filter(Boolean); }
  function render(){
    box.innerHTML = tags().map(function(t, i){
      return '<span class="chip"><b>#'+t.replace(/</g,'&lt;')+'</b><button type="button" data-i="'+i+'" title="Remove" aria-label="Remove tag"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button></span>';
    }).join('');
  }
  box.addEventListener('click', function(e){
    var b = e.target.closest('button[data-i]'); if(!b) return;
    var list = tags(); list.splice(+b.getAttribute('data-i'), 1);
    inp.value = list.join(', '); render();
  });
  inp.addEventListener('input', render);
  render();

  // Suggestions from existing tags (Admin → Tags) while typing the current tag.
  var all = <?= json_encode(App\Tags::names(), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  var sug = document.getElementById('artTagSuggest');
  function suggest(){
    if(!sug) return;
    var parts = inp.value.split(','), cur = parts[parts.length - 1].trim().toLowerCase();
    var have = tags().map(function(t){ return t.toLowerCase(); });
    var hits = cur === '' ? [] : all.filter(function(n){
      var l = n.toLowerCase(); return l.indexOf(cur) !== -1 && have.indexOf(l) === -1;
    }).slice(0, 8);
    sug.innerHTML = hits.map(function(n){
      return '<button type="button" data-tag="'+n.replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;')+'" class="tag-sugg">+ #'+n.replace(/</g,'&lt;')+'</button>';
    }).join('');
    sug.style.display = hits.length ? 'flex' : 'none';
  }
  if(sug){
    sug.addEventListener('mousedown', function(e){ e.preventDefault(); });   // keep focus in the field
    sug.addEventListener('click', function(e){
      var b = e.target.closest('button[data-tag]'); if(!b) return;
      var parts = inp.value.split(','); parts[parts.length - 1] = ' ' + b.getAttribute('data-tag');
      inp.value = parts.map(function(p){ return p.trim(); }).filter(Boolean).join(', ') + ', ';
      inp.dispatchEvent(new Event('input', {bubbles:true})); inp.focus(); suggest();
    });
    inp.addEventListener('input', suggest);
    inp.addEventListener('blur', function(){ setTimeout(function(){ sug.style.display = 'none'; }, 150); });
  }
})();
</script>
<script>
/* Basic info helpers: slug validation + live URL preview, regenerate, reject reason, alt/caption suggestions. */
(function(){
  var $ = function(id){ return document.getElementById(id); };
  var slug = $('f-slug'), title = $('f-title'), state = $('slugState'), url = $('slugUrl'), base = <?= json_encode($siteUrl) ?>;
  function esc(s){ return String(s).replace(/[&<>"]/g, function(c){ return { '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;' }[c]; }); }
  function checkSlug(){
    if (!slug) return;
    var v = slug.value.trim(), ok = v === '' || /^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(v);
    slug.setAttribute('aria-invalid', ok ? 'false' : 'true');
    state.textContent = v === '' ? '' : (ok ? 'Valid' : 'Use lowercase letters, numbers and single hyphens');
    state.className = 'slug-state ' + (v === '' ? '' : (ok ? 'is-ok' : 'is-bad'));
    url.innerHTML = esc(base) + '<b>' + esc(v || '…') + '</b>';
  }
  if (slug) {
    slug.addEventListener('input', checkSlug);
    slug.addEventListener('blur', function(){   // tidy common mistakes instead of rejecting them
      var v = slug.value.trim().toLowerCase().replace(/[\s_]+/g, '-').replace(/[^a-z0-9-]/g, '').replace(/-+/g, '-').replace(/^-|-$/g, '');
      if (v !== slug.value) { slug.value = v; checkSlug(); }
    });
    checkSlug();
  }
  var regen = $('slugRegen');
  if (regen) regen.addEventListener('click', function(){
    var t = title.value.trim(); if (!t) { title.focus(); return; }
    regen.disabled = true; regen.setAttribute('aria-busy', 'true');
    fetch('slug.php?id=<?= (int) $id ?>&fresh=1&title=' + encodeURIComponent(t), { credentials: 'same-origin' })
      .then(function(r){ if (!r.ok) throw 0; return r.json(); })
      .then(function(d){ if (d && d.slug) { slug.value = d.slug; checkSlug(); } })
      .catch(function(){ state.textContent = 'Could not generate a slug. Try again.'; state.className = 'slug-state is-bad'; })
      .then(function(){ regen.disabled = false; regen.removeAttribute('aria-busy'); });
  });
  // Reject needs a reason: the first click reveals the box, the second sends it.
  var rejectBox = $('rejectBox');
  document.querySelectorAll('button[data-wf=reject]').forEach(function(b){
    b.addEventListener('click', function(e){
      if (!rejectBox) return;
      var note = $('f-review-note');
      if (rejectBox.hidden || !note.value.trim()) { e.preventDefault(); rejectBox.hidden = false; note.required = true; note.focus(); }
    });
  });
  // Image metadata suggestions: fill only empty fields, never overwrite the editor's words.
  var sug = $('altSuggest');
  if (sug) sug.addEventListener('click', function(){
    var img = ($('fe_image') || {}).value || '', t = title.value.trim();
    var file = decodeURIComponent((img.split('/').pop() || '').replace(/\.[a-z0-9]+$/i, '')).replace(/[-_]+/g, ' ').replace(/\b\d{6,}\b/g, '').trim();
    var alt = file.split(' ').length >= 3 && /[a-z]{3}/i.test(file) ? file.charAt(0).toUpperCase() + file.slice(1) : t;
    var a = $('f-image-alt'), c = $('f-image-caption');
    if (a && !a.value.trim() && alt) a.value = alt.slice(0, 160);
    if (c && !c.value.trim() && t) c.value = t.slice(0, 200);
    sug.innerHTML = '<i class="fa-solid fa-check" aria-hidden="true"></i>Suggestions added, please check them';
  });
})();
</script>
<script src="seo-analyzer.js?v=<?= filemtime(__DIR__ . '/seo-analyzer.js') ?>"></script>
<script src="article-kit.js?v=<?= filemtime(__DIR__ . '/article-kit.js') ?>" defer></script>
<script>
/* Live SEO analysis of the unsaved draft (debounced; nothing is stored). */
(function(){
  var form = document.getElementById('articleForm'), box = document.getElementById('anLive'), st = document.getElementById('anLiveStatus');
  if (!form || !box || !window.RidhuAnalyzer) return;
  var timer = null, seq = 0, last = '';
  var names = ['title', 'subtitle', 'meta_title', 'meta_desc', 'slug', 'focus_keyword', 'featured_image', 'image_alt', 'image_caption', 'image_credit', 'author_id', 'category_id', 'meta_keywords', 'source', 'published_at', 'canonical_url', 'robots', 'schema_type', 'type'];
  function fields(){
    var f = { mode: 'draft', id: <?= $editing ? (int) $id : 0 ?> };
    names.forEach(function(n){ var el = form.querySelector('[name="' + n + '"]'); if (el) f[n] = el.value; });
    var ta = form.querySelector('[name="content"]'); f.content = ta && ta.ridhuGetHtml ? ta.ridhuGetHtml() : (ta ? ta.value : '');
    f.keyword = f.focus_keyword || '';
    return f;
  }
  function run(){
    var f = fields(), key = JSON.stringify(f);
    if (key === last) return;                       // nothing changed since the last analysis
    if (!f.title.trim() && !f.content.replace(/<[^>]+>/g, '').trim()) { box.innerHTML = '<p class="hint">Start writing to see the analysis.</p>'; return; }
    last = key; var my = ++seq; st.textContent = 'Analysing…'; box.setAttribute('aria-busy', 'true');
    RidhuAnalyzer.request(f).then(function(r){
      if (my !== seq) return;                       // a newer analysis is on its way
      RidhuAnalyzer.render(box, r, { compact: true });
      st.textContent = r.ok ? 'SEO score ' + (r.score == null ? 'n/a' : r.score) + ', AI readiness ' + (r.ai_score == null ? 'n/a' : r.ai_score) + '; ' + r.counts.fail + ' failed, ' + r.counts.warn + ' warnings.' : (r.error || 'Analysis failed.');
    }).catch(function(){ if (my === seq) st.textContent = 'The analysis could not be loaded.'; })
      .then(function(){ box.removeAttribute('aria-busy'); });
  }
  function later(){ clearTimeout(timer); timer = setTimeout(run, 1500); }
  form.addEventListener('input', later);
  form.addEventListener('change', later);
  form.addEventListener('richtext-count', later);
  document.getElementById('anLiveRun').addEventListener('click', function(){ last = ''; run(); });
  setTimeout(run, 800);
})();
</script>
<script>
window.RC = <?= json_encode([
    'id' => $editing ? (int) $id : 0,
    'version' => (int) $baseVersion,
    'status' => $status,
    'api' => 'collab-api.php',
    'csrf' => csrf_token(),
    'me' => ['id' => $meId, 'name' => (string) ($me['name'] ?? '')],
    'staff' => array_map(static fn (array $u): array => [
        'id' => $u['id'], 'name' => $u['name'], 'username' => $u['username'], 'role' => $u['role'], 'designation' => $u['designation'],
        'avatar' => avatar_url((string) $u['avatar']),
    ], $staff),
    'roles' => (static function (): array { $o = []; foreach (App\Collab\Config::ROLES as $k => $r) { $o[$k] = [$r[0], App\Collab\Config::isPublicRole($k)]; } return $o; })(),
    'saved' => $flash !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET',
    'unsaved' => ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST',   // a re-shown form (errors, conflict, resolved choices) is not saved
    'canEdit' => (bool) $canEditStory,
    // the person's working copy on the server (its fields are fetched by collab.js), and how this page was opened
    'draft' => $draftRow === null ? null : ['key' => $draftRow['draft_key'], 'rev' => (int) $draftRow['rev'], 'base' => (int) $draftRow['base_version'],
        'hash' => (string) $draftRow['client_hash'], 'at' => date('c', (int) strtotime((string) $draftRow['updated_at']))],
    'draftKey' => $draftKey,
    'newKey' => $issuedKey,                                              // the key this page's first autosave uses
    'openDraft' => !$editing && $draftKey !== null && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET',   // ?draft=: continue that story
    'checkpoint' => $checkpointId,
    'published' => in_array($status, ['published', 'scheduled'], true),
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?>;
</script>
<script src="collab.js?v=<?= (int) @filemtime(__DIR__ . '/collab.js') ?>" defer></script>
<?php require __DIR__ . '/includes/foot.php';
