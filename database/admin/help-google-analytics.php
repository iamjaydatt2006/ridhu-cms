<?php

declare(strict_types=1);

/** Step-by-step guide: getting the Google Analytics 4 Measurement ID and API secret for Site Settings → Tracking & Analytics. */
require __DIR__ . '/includes/guard.php';

App\Auth::requireRole('admin');   // same people who can open Site Settings

$videoSearchHi = 'https://www.youtube.com/results?search_query=' . rawurlencode('google analytics 4 measurement id kaise banaye');
$videoSearch   = 'https://www.youtube.com/results?search_query=' . rawurlencode('how to create google analytics 4 property measurement id');

$steps = [
    ['Google Analytics खोलें', 'Open Google Analytics',
        'अपने Gmail अकाउंट से <a href="https://analytics.google.com/" target="_blank" rel="noopener">analytics.google.com</a> पर लॉगिन करें। पहली बार हो तो <b>Start measuring</b> दबाएँ। पहले से अकाउंट है तो नीचे बाईं तरफ़ <b>Admin</b> (गियर ⚙) पर जाएँ।'],
    ['Account बनाएँ', 'Create an account',
        'Admin → <b>Create → Account</b>। Account name में <code>' . e(site_name()) . '</code> लिखें → <b>Next</b>। (अकाउंट पहले से है तो यह स्टेप छोड़ दें।)'],
    ['Property बनाएँ', 'Create a property',
        'Property name: <code>' . e(site_domain() ?: 'example.com') . '</code> · Reporting time zone: <b>India</b> · Currency: <b>Indian Rupee (₹)</b> → <b>Next</b> → अपनी business details भरें → <b>Create</b>।'],
    ['Web data stream बनाएँ', 'Add a web data stream',
        '<b>Choose a platform</b> में <b>Web</b> चुनें → Website URL: <code>' . e(rtrim(App\Seo::origin(), '/')) . '</code> → Stream name: <code>' . e(site_name()) . ' Website</code> → <b>Create stream</b>।'],
    ['Measurement ID कॉपी करें', 'Copy the Measurement ID',
        'खुलने वाले पेज में ऊपर दाईं तरफ़ <b>Measurement ID</b> दिखता है, जो <code>G-</code> से शुरू होता है (जैसे <code>G-AB12CD34EF</code>)। इसे कॉपी करें। बाद में भी यह <b>Admin → Data streams →</b> अपना stream खोलने पर मिलता है।'],
    ['Admin में लगाएँ', 'Paste it in the admin',
        '<a href="settings.php">Site Settings</a> → <b>Tracking &amp; Analytics</b> → पहले बॉक्स <b>Google Analytics 4 — Measurement ID</b> में पेस्ट करें → नीचे <b>Save</b>। इतने से साइट के हर पेज पर Analytics चालू हो जाता है।'],
    ['API secret बनाएँ (वैकल्पिक)', 'Create an API secret (optional)',
        'यह सिर्फ़ तब चाहिए जब आगे सर्वर से Analytics में events भेजने हों। साधारण पेज-व्यू गिनने के लिए इसकी <b>ज़रूरत नहीं</b> है। चाहें तो: <b>Admin → Data streams →</b> अपना stream → <b>Measurement Protocol API secrets → Create</b> → कोई नाम दें → बनी हुई <b>Secret value</b> कॉपी करके दूसरे बॉक्स <b>API secret key</b> में पेस्ट करें → <b>Save</b>।'],
    ['जाँचें कि चल रहा है', 'Check that it works',
        'Analytics में <b>Reports → Realtime</b> खोलें, फिर दूसरे टैब/फ़ोन में <a href="../" target="_blank" rel="noopener">अपनी साइट</a> खोलें। 1 मिनट में Realtime में आपका एक यूज़र दिखना चाहिए। (विज्ञापन-ब्लॉकर बंद रखें।)'],
];

$adminTitle  = 'Google Analytics — Help';
$adminActive = 'settings';
require __DIR__ . '/includes/head.php';
?>
<div class="page-head">
  <div><h1>Google Analytics ID और key कैसे बनाएँ</h1><p>How to get the Measurement ID and API secret — about 5 minutes, free</p></div>
  <a class="btn ghost" href="settings.php"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i>Back to Site Settings</a>
</div>

<div class="panel" style="max-width:820px">
  <div class="panel-head"><h2 class="panel-title">वीडियो ट्यूटोरियल / Video tutorials</h2></div>
  <div class="panel-body pad" style="display:flex;gap:12px;flex-wrap:wrap">
    <a class="btn" href="<?= e($videoSearchHi) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-circle-play" aria-hidden="true"></i>हिंदी वीडियो देखें</a>
    <a class="btn ghost" href="<?= e($videoSearch) ?>" target="_blank" rel="noopener"><i class="fa-solid fa-circle-play" aria-hidden="true"></i>English videos</a>
    <a class="btn ghost" href="https://support.google.com/analytics/answer/9304153" target="_blank" rel="noopener">Google की official guide</a>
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
      <li><b>Measurement ID</b> सार्वजनिक होता है और पेज के सोर्स में दिखता है — यह सामान्य है। <b>API secret</b> निजी है, इसे किसी को न दें और चैट या सोशल मीडिया पर न डालें।</li>
      <li>ID हमेशा <code>G-</code> से शुरू होता है। <code>UA-</code> वाला पुराना Universal Analytics अब बंद हो चुका है।</li>
      <li>Realtime में डेटा तुरंत दिखता है, पर बाक़ी रिपोर्टों में आँकड़े आने में <b>24–48 घंटे</b> लग सकते हैं।</li>
      <li>साइट का हर सार्वजनिक पेज गिना जाएगा; एडमिन पेज नहीं गिने जाते।</li>
      <li><b>Google Ads ID</b> (<code>AW-…</code>) अलग चीज़ है: <a href="https://ads.google.com/" target="_blank" rel="noopener">Google Ads</a> → Tools → <b>Google tag</b> में मिलती है, और वह तीसरे बॉक्स में जाती है। दोनों एक साथ भी भरे जा सकते हैं।</li>
      <li>बंद करना हो तो Measurement ID का बॉक्स ख़ाली करके Save करें।</li>
    </ul>
  </div>
</div>
<?php require __DIR__ . '/includes/foot.php';
