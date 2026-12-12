-- ============================================================================
--  DEMO CONTENT: the "Blue Tick News" sample site (Ridhu CMS demo data).
--  Loaded only when "Install demo content" is ticked in install.php (or by CI).
--  It replaces the neutral rows of install.sql; install.sql must be imported first.
--  Not part of a real website's configuration: nothing in the CMS code depends on it.
-- ============================================================================
SET NAMES utf8mb4;
SET @OLD_TIME_ZONE=@@TIME_ZONE;
SET TIME_ZONE='+00:00';   -- the TIMESTAMP values below are UTC, like install.sql
SET FOREIGN_KEY_CHECKS=0;

DELETE FROM `advertisements`;
INSERT INTO `advertisements` VALUES
(1,'Leaderboard Banner','header_leaderboard','/assets/uploads/ads/ad-leaderboard-v1.jpg',NULL,'',0,0,NULL,NULL,1,'2026-06-20 20:03:28'),
(2,'Home Banner — Below Hero','below_hero','/assets/uploads/ads/ad-below-hero-v1.jpg',NULL,'https://example.com',0,0,NULL,NULL,1,'2026-06-20 20:03:28'),
(3,'Sidebar Box','sidebar_300x250','/assets/uploads/ads/ad-sidebar-v1.jpg',NULL,'',0,0,NULL,NULL,1,'2026-06-20 20:03:28'),
(4,'Above-Footer Banner','footer','/assets/uploads/ads/ad-footer-v1.jpg',NULL,'https://example.com',0,0,NULL,NULL,1,'2026-06-20 20:03:28'),
(10,'Home Banner 3','home_mid_3','/assets/uploads/ads/ad-home-mid-3-v1.jpg',NULL,'',0,0,NULL,NULL,1,'2026-06-22 07:40:26');

DELETE FROM `categories`;
INSERT INTO `categories` VALUES
(1,NULL,'देश','india','','#d11a2a',NULL,1,1,1,'India News','Latest India news — politics, policy, states and national affairs.','2026-06-20 12:38:29'),
(2,NULL,'दुनिया','world',NULL,'#0891b2',NULL,2,1,1,'World News','Global news — international affairs, diplomacy, conflict and economy.','2026-06-20 12:38:29'),
(3,NULL,'खेल','sports',NULL,'#ea580c',NULL,3,1,1,'Sports News','Cricket, football and all sports — scores, results and analysis.','2026-06-20 12:38:29'),
(4,NULL,'मनोरंजन','entertainment',NULL,'#db2777',NULL,4,1,1,'Entertainment News','Bollywood, OTT, celebrities, music and showbiz updates.','2026-06-20 12:38:29'),
(5,NULL,'टेक्नोलॉजी','technology',NULL,'#c40000',NULL,5,1,1,'Technology News','Gadgets, apps, AI, startups and the latest in tech.','2026-06-20 12:38:29'),
(6,NULL,'फोटो','photos',NULL,'#0ea5e9',NULL,13,1,0,'Photo Gallery','Top news in pictures — galleries and visual stories.','2026-06-20 12:38:29'),
(7,NULL,'लाइफस्टाइल','lifestyle',NULL,'#7c3aed',NULL,7,1,1,'Lifestyle','Food, travel, fashion, relationships and wellbeing.','2026-06-20 12:38:29'),
(8,NULL,'सेहत','health',NULL,'#16a34a',NULL,8,1,1,'Health News','Health, fitness, medicine and wellness news and advice.','2026-06-20 12:38:29'),
(9,NULL,'बिज़नेस','business',NULL,'#0d9488',NULL,9,1,1,'Business News','Markets, economy, companies, money and personal finance.','2026-06-20 12:38:29'),
(10,NULL,'एक्सप्लेनर','explainer',NULL,'#475569',NULL,10,1,1,'Explainers','In-depth explainers that break down the big stories.','2026-06-20 12:38:29'),
(11,NULL,'शहर','city-news',NULL,'#b45309',NULL,11,1,1,'City News','Local and city news from across the country.','2026-06-20 12:38:29'),
(12,NULL,'राजनीति','politics',NULL,'#6d28d9',NULL,12,1,1,'Politics News','Political news, parties, leaders and policy.','2026-06-20 12:38:29'),
(13,NULL,'वायरल','viral',NULL,'#e11d48',NULL,6,1,1,'Viral & Trending','Trending stories, viral videos and what the internet is talking about.','2026-06-20 12:38:29'),
(14,NULL,'विचार','opinion',NULL,'#334155',NULL,14,1,1,'Opinion & Editorials','Opinion, editorials and expert columns.','2026-06-20 12:38:29'),
(15,NULL,'चुनाव','elections',NULL,'#9333ea',NULL,15,1,1,'Election News','Election coverage, results, candidates and analysis.','2026-06-20 12:38:29'),
(16,NULL,'ऑटो','auto',NULL,'#0369a1',NULL,16,1,1,'Auto News','Cars, bikes, EVs, launches and reviews.','2026-06-20 12:38:29'),
(17,NULL,'शिक्षा-करियर','education-career',NULL,'#0d9488',NULL,17,1,1,'Education & Career','Education, exams, jobs and career guidance.','2026-06-20 12:38:29'),
(18,NULL,'मूवी रिव्यू','movie-reviews',NULL,'#c026d3',NULL,18,1,1,'Movie Reviews','Film reviews, ratings and recommendations.','2026-06-20 12:38:29');

DELETE FROM `pages`;
INSERT INTO `pages` VALUES
(1,'about-us','About Us','About Blue Tick News — an independent English news portal covering India and the world.','<h2>Who we are</h2><p>Blue Tick News is an independent digital news organisation covering India and the world. We report on politics, business, sports, entertainment, technology, health and more — with a commitment to speed, accuracy and fairness.</p><h2>Our mission</h2><p>We believe credible information is a public good. Our mission is to bring every major story to our readers clearly and without bias, so they can make sense of a fast-changing world.</p><h2>Our values</h2><ul><li><strong>Accuracy:</strong> we verify before we publish.</li><li><strong>Independence:</strong> our newsroom is free from outside influence.</li><li><strong>Fairness:</strong> we present multiple sides of a story.</li><li><strong>Accountability:</strong> we correct mistakes openly.</li></ul><p>Have a tip or feedback? Reach us through our <a href=\"/contact-us.php\">Contact</a> page.</p>','2026-06-22 11:06:22'),
(2,'privacy-policy','Privacy Policy','How Blue Tick News collects, uses and protects your personal information.','<p>This Privacy Policy explains how Blue Tick News (\"we\", \"us\") collects, uses and protects information when you use our website.</p><h2>Information we collect</h2><p>We may collect information you provide directly (such as your email when you subscribe or contact us) and information collected automatically (such as your IP address, browser type, pages visited and cookies).</p><h2>How we use information</h2><ul><li>To operate, maintain and improve our website</li><li>To send newsletters and updates you request</li><li>To measure traffic and understand how readers use our content</li><li>To display relevant advertising</li></ul><h2>Cookies</h2><p>We use cookies and similar technologies as described in our <a href=\"/cookie-policy.php\">Cookie Policy</a>. You can control cookies through your browser settings.</p><h2>Your rights</h2><p>You may request access to, correction of, or deletion of your personal data by contacting us at blueticknews@gmail.com.</p><h2>Changes</h2><p>We may update this policy from time to time. Continued use of the site after changes constitutes acceptance of the revised policy.</p>','2026-06-22 11:06:22'),
(3,'terms-of-use','Terms of Use','The terms and conditions governing your use of Blue Tick News website.','<p>By accessing and using Blue Tick News, you agree to these Terms of Use. Please read them carefully.</p><h2>Use of content</h2><p>All content on this site is the property of Blue Tick News or its licensors and is protected by copyright. You may share links to our articles, but you may not reproduce, republish or redistribute our content without permission.</p><h2>User conduct</h2><p>You agree not to misuse the site, attempt to disrupt its operation, post unlawful or abusive material, or infringe the rights of others.</p><h2>Accuracy of content</h2><p>We strive for accuracy but do not warrant that all content is complete, current or error-free. See our <a href=\"/disclaimer.php\">Disclaimer</a> for more.</p><h2>Limitation of liability</h2><p>Blue Tick News is not liable for any loss or damage arising from your use of, or reliance on, content published on this site.</p><h2>Changes</h2><p>We may revise these terms at any time. Your continued use of the site indicates acceptance of the current terms.</p>','2026-06-22 11:06:22'),
(4,'cookie-policy','Cookie Policy','How and why Blue Tick News uses cookies, and how you can control them.','<p>This Cookie Policy explains how Blue Tick News uses cookies and similar technologies on our website.</p><h2>What are cookies?</h2><p>Cookies are small text files stored on your device that help websites remember your preferences and understand how you use them.</p><h2>Types of cookies we use</h2><ul><li><strong>Essential cookies</strong> — required for the site to function.</li><li><strong>Analytics cookies</strong> — help us measure traffic and improve content.</li><li><strong>Advertising cookies</strong> — used to show relevant ads.</li></ul><h2>Managing cookies</h2><p>You can accept or refuse cookies through your browser settings. Disabling some cookies may affect how parts of the site work.</p>','2026-06-22 11:06:22'),
(5,'disclaimer','Disclaimer','Important information about the accuracy of content and external links on Blue Tick News.','<h2>General</h2><p>The information on Blue Tick News is provided for general informational purposes only. While we make every effort to keep it accurate and up to date, we make no representations or warranties of any kind about its completeness, accuracy or reliability.</p><h2>External links</h2><p>Our site may contain links to external websites that are not operated by us. We have no control over their content and accept no responsibility for them.</p><h2>No liability</h2><p>Any reliance you place on information from this site is strictly at your own risk. Blue Tick News will not be liable for any loss or damage arising from its use.</p><h2>Professional advice</h2><p>Nothing on this site constitutes professional, legal, financial or medical advice. Please consult a qualified professional where appropriate.</p>','2026-06-22 11:06:22'),
(6,'advertise','Advertise With Us','Reach engaged readers across India with display, native and newsletter advertising on Blue Tick News.','<h2>Advertise with Blue Tick News</h2><p>Reach a large, engaged audience of readers across India and beyond. We offer a range of advertising solutions designed to deliver real results for your brand.</p><h2>What we offer</h2><ul><li>Display banners — leaderboard, in-article and sidebar placements</li><li>Sponsored content and native articles</li><li>Homepage takeovers and category sponsorships</li><li>Newsletter and video placements</li></ul><p>To request our media kit and rates, write to <strong>blueticknews@gmail.com</strong> or use our <a href=\"/contact-us.php\">Contact</a> page.</p>','2026-06-22 11:06:22'),
(7,'contact-us','Contact Us','Get in touch with Blue Tick News — news tips, feedback, advertising and general enquiries.','<h2>Get in touch</h2><p>We would love to hear from you — whether it is a news tip, feedback on our coverage, a correction, or a partnership enquiry.</p><ul><li><strong>Newsroom / tips:</strong> blueticknews@gmail.com</li><li><strong>Advertising:</strong> blueticknews@gmail.com</li><li><strong>General:</strong> blueticknews@gmail.com</li></ul><p>For advertising opportunities, see our <a href=\"/advertise\">Advertise With Us</a> page.</p>','2026-06-22 11:06:22');

DELETE FROM `settings` WHERE setting_key IN ('comments_moderation','contact_address','contact_ads_email','contact_email','contact_general_email','contact_phone','default_meta_desc','edition_en_url','edition_hi_url','footer_about','google_ads_id','og_default_image','posts_per_page','site_name','site_tagline','social_facebook','social_instagram','social_whatsapp','social_x','social_youtube','trending_tags','youtube_live_id','install_profile');
INSERT INTO `settings` VALUES
('comments_moderation','1'),
('contact_address',''),
('contact_ads_email','blueticknews@gmail.com'),
('contact_email','blueticknews@gmail.com'),
('contact_general_email','blueticknews@gmail.com'),
('contact_phone',''),
('default_meta_desc','Latest news from India and the world — politics, business, sports, entertainment, technology and education.'),
('edition_en_url','https://blueticknews.com'),
('edition_hi_url','https://hindi.blueticknews.com'),
('footer_about','Blue Tick News is an independent news portal that brings you every major story from India and the world — fast, fair and reliable. The truth, only the truth.'),
('google_ads_id',''),
('og_default_image','https://blueticknews.com/assets/img/og-cover.jpg'),
('posts_per_page','12'),
('site_name','Blue Tick News'),
('site_tagline','Every big story. The truth, only the truth.'),
('social_facebook','https://www.facebook.com/profile.php?id=61596087830212'),
('social_instagram','https://www.instagram.com/bharatvistaarnews'),
('social_whatsapp','#'),
('social_x','https://x.com/Bharatvistaar'),
('social_youtube',''),
('trending_tags','Budget2026, Monsoon, Elections2026, StockMarket, TeamIndia, BoxOffice, WeatherAlert, TechSummit, FuelPrices, Cricket'),
('youtube_live_id',''),
('install_profile','demo');

DELETE FROM `users`;
INSERT INTO `users` VALUES
(1,'Editorial Team','admin@blueticknews.com','admin','!disabled','admin','','The editorial team at Blue Tick News.','Blue Tick News','','','active','2026-06-25 16:23:24','2026-06-20 09:09:48','2026-06-25 10:53:24'),
(24,'India Desk','india-desk@blueticknews.com','india-desk','!disabled','author','','India Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','','','active',NULL,'2026-06-22 05:59:58','2026-06-22 12:02:59'),
(25,'World Desk','world-desk@blueticknews.com','world-desk','!disabled','author','','World Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:58','2026-06-22 11:13:50'),
(26,'Sports Desk','sports-desk@blueticknews.com','sports-desk','!disabled','author','','Sports Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:58','2026-06-22 11:13:50'),
(27,'Entertainment Desk','entertainment-desk@blueticknews.com','entertainment-desk','!disabled','author','','Entertainment Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:58','2026-06-22 11:13:50'),
(28,'Technology Desk','technology-desk@blueticknews.com','technology-desk','!disabled','author','','Technology Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:58','2026-06-22 11:13:50'),
(29,'Photos Desk','photos-desk@blueticknews.com','photos-desk','!disabled','author','','Photos Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:58','2026-06-22 11:13:50'),
(30,'Lifestyle Desk','lifestyle-desk@blueticknews.com','lifestyle-desk','!disabled','author','','Lifestyle Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:58','2026-06-22 11:13:50'),
(31,'Health Desk','health-desk@blueticknews.com','health-desk','!disabled','author','','Health Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:58','2026-06-22 11:13:50'),
(32,'Business Desk','business-desk@blueticknews.com','business-desk','!disabled','author','','Business Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:58','2026-06-22 11:13:50'),
(33,'Explainer Desk','explainer-desk@blueticknews.com','explainer-desk','!disabled','author','','Explainer Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:59','2026-06-22 11:13:50'),
(34,'City News Desk','city-news-desk@blueticknews.com','city-news-desk','!disabled','author','','City News Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:59','2026-06-22 11:13:50'),
(35,'Politics Desk','politics-desk@blueticknews.com','politics-desk','!disabled','author','','Politics Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:59','2026-06-22 11:13:50'),
(36,'Viral Desk','viral-desk@blueticknews.com','viral-desk','!disabled','author','','Viral Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:59','2026-06-22 11:13:50'),
(37,'Opinion Desk','opinion-desk@blueticknews.com','opinion-desk','!disabled','author','','Opinion Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:59','2026-06-22 11:13:50'),
(38,'Elections Desk','elections-desk@blueticknews.com','elections-desk','!disabled','author','','Elections Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:59','2026-06-22 11:13:50'),
(39,'Auto Desk','auto-desk@blueticknews.com','auto-desk','!disabled','author','','Auto Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:59','2026-06-22 11:13:50'),
(40,'Education Career Desk','education-career-desk@blueticknews.com','education-career-desk','!disabled','author','','Education Career Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:59','2026-06-22 11:13:50'),
(41,'Movie Reviews Desk','movie-reviews-desk@blueticknews.com','movie-reviews-desk','!disabled','author','','Movie Reviews Desk brings you the latest coverage from Blue Tick News newsroom.','Editorial Desk','',NULL,'active',NULL,'2026-06-22 05:59:59','2026-06-22 11:13:50'),
(42,'Imtiyaz Ahmed','imtiyaz.ahmed@blueticknews.com','imtiyaz-ahmed','!disabled','author','','Imtiyaz Ahmed is the Chief Editor of Blue Tick News.','Chief Editor','','','active',NULL,'2026-10-09 12:00:00','2026-10-09 12:00:00');

SET FOREIGN_KEY_CHECKS=1;
SET TIME_ZONE=@OLD_TIME_ZONE;
