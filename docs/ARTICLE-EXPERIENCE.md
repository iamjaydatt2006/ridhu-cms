# Article experience

Every story page (`article.php`) is built from components in `src/ArticleKit` (HTML) and `assets/js/article.js`
(behaviour). **Admin → System → Article Experience** sets them for the site; each story can override any of them in its
editor (**Article experience & engagement**). Effective value: the story's choice → the site setting → the built-in
default. The editor shows the site value next to every switch ("Site setting (on)") and marks overrides.

| Component | What it shows | Data |
|---|---|---|
| Reading progress | thin bar at the top, fills while reading the story text | – |
| Reading time / word count | minutes at 200 words a minute, counted from the story body only (no Read Also cards, embeds, captions) | story content, on every render |
| Key takeaways | up to five points near the top; suggestions from the text appear only after an editor ticks “checked” | `article_extras.takeaways`, `takeaways_reviewed` |
| Listen to this story | the device's own speech engine (Web Speech API; no audio files, no outside service, nothing uploaded): headline, summary and the visible story text, each block once and in order (no ads, captions, tables, Read Also cards, buttons or hidden text); sentences joined into short pieces with a pause between paragraphs; amounts, abbreviations and units read in full. Play / Pause / Resume / Stop, speed 0.75×–2×, a list of the installed voices (Indian English preferred, then the best English voice, else the device default; the choice and the speed are remembered). One session per page; pause/resume keeps the position (Android: from the last word); a message where the browser has no speech. Or a recorded file | `article_extras.audio_url` |
| Text size | A− A+ Reset, story text only, remembered (applied before the text is drawn) | localStorage `rt-font-scale` |
| Share | WhatsApp, X, Telegram, Facebook, LinkedIn, copy link, native share (existing component) | – |
| Author box | photo, role, short bio, “Covers:” (expertise), profiles, archive link — only fields filled in People & Reporters | `users` |
| Corrections & updates | public log: type (correction, clarification, update), time, editor, title, description; visible corrections and clarifications are added to NewsArticle as `correction` (CorrectionComment); a visible change moves the story's modified time | `article_corrections` |
| Read Also cards | `[read-also id="123" title="…" label="…" thumb="no"]` on its own line, inserted from the editor's picker; only published stories become cards, anything else disappears | articles |
| Related stories | three stories from the same section after the story (existing) | articles |
| Channel box | WhatsApp Channel / Telegram links (official addresses only), after the story or inside it after paragraph N | settings `ax_channel_*` |
| Relative times | “Just now”, “5 minutes ago”, “3 hours ago” for 24 hours, then the date; `datetime` and `title` keep the exact time | – |
| Click-to-load | YouTube (thumbnail, no-cookie, autoplay after the click), Vimeo, Dailymotion and X / Instagram / TikTok posts load only on click; the placeholder keeps the video's aspect ratio | – |

**Breaking ticker** (header, switched on in Appearance → Header): headlines from Article Experience → Breaking ticker
inside their start / end window (priority, at most five); otherwise stories marked “Breaking” from the last 24 hours
(configurable); otherwise the latest headlines labelled “Latest” (optional). Readers can pause it and close it for their
visit (hidden before the first paint next time, no layout shift).

**Ads**: the Ads module and Integrations → Advertising (AdSense, categories, in-article rules). Placements on story pages:
`article_top`, `above_title`, `below_title`, `below_image`, `in_article`, `after_article`, `related`, `sidebar_top`,
`sidebar_300x250`, `sidebar_bottom`. A placement can be switched off for every story (Article Experience → Ad placements)
or for one story (its editor); “No ads on this story” removes all. Containers carry `.ad-slot-leaderboard`,
`.ad-slot-in-article`, `.ad-slot-sidebar`, `.ad-slot-responsive` and the reserved height of the ad. Previews show labelled
placeholders and never request a real ad (and count no view).

**SEO** stays in `App\Seo`: one NewsArticle (headline, description, image, dates in ISO 8601 with the site offset,
author Person with jobTitle / sameAs / url from the author record, publisher Organization with logo, mainEntityOfPage,
articleSection, keywords, wordCount, inLanguage), BreadcrumbList Home → section → story, `max-image-preview:large`,
canonical, Open Graph and `summary_large_image`. Sitemaps are unchanged.

No dark mode is added: the site design is light only.

Migration `article_kit_v1` (`src/ArticleKit/Schema.php`). Tests: `php tools/article-kit-test.php --yes --base=URL`.
