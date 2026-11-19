<?php

declare(strict_types=1);

/** Step-by-step guide: creating a YouTube Data API v3 key for the Live TV page. */
require __DIR__ . '/includes/guard.php';

App\Auth::requirePermission('live_tv');

$videoSearch = 'https://www.youtube.com/results?search_query=' . rawurlencode('how to create youtube data api v3 key');
$videoSearchHi = 'https://www.youtube.com/results?search_query=' . rawurlencode('youtube data api v3 key kaise banaye');

$steps = [
    ['Google Cloud Console खोलें', 'Open Google Cloud Console',
        'अपने Gmail अकाउंट से <a href="https://console.cloud.google.com/" target="_blank" rel="noopener">console.cloud.google.com</a> पर लॉगिन करें। पहली बार पूछे तो Terms स्वीकार करें — यह मुफ़्त है, कार्ड की ज़रूरत नहीं।'],
    ['नया Project बनाएँ', 'Create a project',
        'ऊपर <b>project selector</b> → <b>New Project</b> पर क्लिक करें। नाम दें (जैसे <code>' . e(site_name()) . '</code>) → <b>Create</b>। ऊपर यही project चुना हुआ होना चाहिए।'],
    ['YouTube Data API v3 चालू करें', 'Enable the YouTube Data API v3',
        '<a href="https://console.cloud.google.com/apis/library/youtube.googleapis.com" target="_blank" rel="noopener">YouTube Data API v3</a> का पेज खोलें → <b>Enable</b> पर क्लिक करें।'],
    ['API Key बनाएँ', 'Create the API key',
        '<a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">APIs &amp; Services → Credentials</a> खोलें → <b>+ Create credentials</b> → <b>API key</b>। एक key बनेगी जो <code>AIza…</code> से शुरू होती है (39 अक्षर) — इसे <b>Copy</b> करें।'],
    ['Key को सुरक्षित करें (सलाह)', 'Restrict the key (recommended)',
        'Key के नाम पर क्लिक करें → <b>API restrictions</b> में <b>Restrict key</b> चुनें और सिर्फ़ <b>YouTube Data API v3</b> टिक करें → <b>Save</b>। <b>Application restrictions</b> को <b>None</b> ही रहने दें — वेबसाइट सर्वर से YouTube को कॉल करती है, इसलिए "Websites" restriction लगाने पर यह काम नहीं करेगा।'],
    ['यहाँ Admin में लगाएँ', 'Add it here in the admin',
        '<a href="live-tv.php">Settings → Live TV</a> खोलें। <b>YouTube Channel</b> में अपने चैनल का लिंक (जैसे <code>https://www.youtube.com/@YourChannel</code>) और <b>YouTube Data API v3 key</b> में कॉपी की हुई key पेस्ट करें → <b>Save</b>। हरा "connected" बॉक्स दिखे तो सब सही है।'],
];

$adminTitle  = 'YouTube & Live TV — Help';
$adminActive = 'livetv';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>YouTube Data API v3 key कैसे बनाएँ</h1><p>How to create a YouTube API key for the Live TV page — about 5 minutes, free</p></div>
  <a class="btn ghost" href="live-tv.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to Live TV</a>
</div>

<div class="panel" style="max-width:820px">
  <div class="panel-head"><h2 class="panel-title">वीडियो ट्यूटोरियल / Video tutorials</h2></div>
  <div class="panel-body pad" style="display:flex;gap:12px;flex-wrap:wrap">
    <a class="btn" href="<?= e($videoSearchHi) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-circle-play" aria-hidden="true"></i>हिंदी वीडियो देखें</a>
    <a class="btn ghost" href="<?= e($videoSearch) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-circle-play" aria-hidden="true"></i>English videos</a>
    <a class="btn ghost" href="https://developers.google.com/youtube/v3/getting-started" target="_blank" rel="noopener">Google की official guide</a>
  </div>
</div>

<div class="panel" style="max-width:820px">
  <div class="panel-head"><h2 class="panel-title">Step-by-step</h2></div>
  <div class="panel-body pad" style="display:flex;flex-direction:column;gap:20px">
    <?php foreach ($steps as $i => [$hi, $en, $body]): ?>
    <div style="display:flex;gap:16px;align-items:flex-start">
      <div style="flex:0 0 32px;height:32px;border-radius:50%;background:var(--brand);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700"><?= $i + 1 ?></div>
      <div style="line-height:1.65">
        <div style="font-weight:700"><?= e($hi) ?> <span style="font-weight:400;color:var(--muted)">· <?= e($en) ?></span></div>
        <div style="font-size:var(--fs-md);margin-top:4px"><?= $body ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>

<div class="panel" style="max-width:820px">
  <div class="panel-head"><h2 class="panel-title">ध्यान दें / Tips</h2></div>
  <div class="panel-body pad" style="line-height:1.7;font-size:var(--fs-md)">
    <ul style="margin:0;padding-left:20px">
      <li>Key मुफ़्त है — रोज़ लगभग 10,000 units मिलते हैं, और साइट YouTube डेटा cache करती है, इसलिए यह सीमा पार नहीं होगी।</li>
      <li>नई key चालू होने में 2–5 मिनट लग सकते हैं।</li>
      <li>"Not connected" दिखे तो जाँचें: API Enable है (Step 3) और चैनल का लिंक सही है।</li>
      <li>Key किसी के साथ शेयर न करें और सोशल मीडिया या चैट पर न डालें — इसे सिर्फ़ यहाँ Admin में पेस्ट करें।</li>
    </ul>
  </div>
</div>

<div class="panel" id="live-id" style="max-width:820px;scroll-margin-top:90px">
  <div class="panel-head"><h2 class="panel-title">Live video ID कैसे मिलेगा? <span style="font-weight:400;color:var(--muted)">· Going live on the Live TV page</span></h2></div>
  <div class="panel-body pad" style="display:flex;flex-direction:column;gap:20px">
    <p style="margin:0;font-size:var(--fs-md);line-height:1.7">
      यह बॉक्स <b>optional</b> है। खाली रहने पर Live TV पेज आपके चैनल के सारे वीडियो एक के बाद एक चलाता है।
      जब आप YouTube पर <b>लाइव</b> जाएँ, तब उस लाइव का लिंक/ID यहाँ डालें — Live TV पेज और कैटेगरी पेजों के साइडबार प्लेयर में वही लाइव चलेगा।
    </p>
    <div style="display:flex;gap:12px;flex-wrap:wrap">
      <a class="btn" href="<?= e('https://www.youtube.com/results?search_query=' . rawurlencode('youtube live stream kaise kare')) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-circle-play" aria-hidden="true"></i>YouTube पर लाइव कैसे करें (वीडियो)</a>
      <a class="btn ghost" href="https://support.google.com/youtube/answer/2474026" target="_blank" rel="noopener">YouTube की official live guide</a>
    </div>
    <?php
    $liveSteps = [
        ['YouTube पर लाइव शुरू करें', 'Start the live stream',
            '<a href="https://studio.youtube.com/" target="_blank" rel="noopener">YouTube Studio</a> खोलें → ऊपर <b>Create</b> → <b>Go live</b>। पहली बार लाइव चालू करने पर YouTube को इसे enable करने में 24 घंटे तक लग सकते हैं, इसलिए पहले से तैयारी रखें।'],
        ['लाइव का लिंक कॉपी करें', 'Copy the live link',
            'Live control room में <b>Share</b> → <b>Copy link</b> दबाएँ, या लाइव वीडियो खोलकर ब्राउज़र के address bar से लिंक कॉपी करें। लिंक ऐसा दिखेगा:<br><code>https://www.youtube.com/live/<b style="color:var(--ink)">AbCdEfGhIjK</b></code> या <code>https://youtu.be/<b style="color:var(--ink)">AbCdEfGhIjK</b></code>'],
        ['ID पहचानें', 'Find the ID',
            'लिंक के आखिर में जो <b>11 अक्षर</b> हैं (ऊपर लाल रंग में), वही <b>Live video ID</b> है। आप पूरा लिंक भी पेस्ट कर सकते हैं — साइट ID अपने-आप निकाल लेती है।'],
        ['Admin में लगाएँ', 'Paste it in the admin',
            '<a href="live-tv.php">Settings → Live TV</a> → <b>Live video ID</b> बॉक्स में लिंक या ID पेस्ट करें → <b>Save &amp; Connect</b>। अब Live TV पेज पर आपका लाइव चलने लगेगा।'],
        ['लाइव खत्म होने के बाद', 'After the stream ends',
            '<b>Live video ID</b> बॉक्स को <b>खाली</b> करके फिर से <b>Save</b> करें — ताकि पेज दोबारा चैनल के सारे वीडियो चलाने लगे, पुराना लाइव बार-बार न चले।'],
    ];
    foreach ($liveSteps as $i => [$hi, $en, $body]): ?>
    <div style="display:flex;gap:16px;align-items:flex-start">
      <div style="flex:0 0 32px;height:32px;border-radius:50%;background:var(--ink);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700"><?= $i + 1 ?></div>
      <div style="line-height:1.65">
        <div style="font-weight:700"><?= e($hi) ?> <span style="font-weight:400;color:var(--muted)">· <?= e($en) ?></span></div>
        <div style="font-size:var(--fs-md);margin-top:4px"><?= $body ?></div>
      </div>
    </div>
    <?php endforeach; ?>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
