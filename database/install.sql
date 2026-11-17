-- Ridhu CMS install data. Password hashes are intentionally replaced with '!disabled'
-- (no password can match). install.php sets the admin password during setup; other
-- seeded accounts stay locked until an admin sets a password in Admin -> People.
/*M!999999\- enable the sandbox mode */ 

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;
DROP TABLE IF EXISTS `advertisements`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `advertisements` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(150) NOT NULL,
  `placement` varchar(40) NOT NULL DEFAULT 'header_leaderboard',
  `image` text DEFAULT NULL,
  `html_code` text DEFAULT NULL,
  `target_url` varchar(255) DEFAULT NULL,
  `impressions` bigint(20) unsigned DEFAULT 0,
  `clicks` bigint(20) unsigned DEFAULT 0,
  `start_date` date DEFAULT NULL,
  `end_date` date DEFAULT NULL,
  `is_active` tinyint(1) DEFAULT 1,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_placement` (`placement`,`is_active`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `advertisements` DISABLE KEYS */;
INSERT INTO `advertisements` VALUES
(1,'Leaderboard Banner','header_leaderboard','/assets/uploads/up_af8806bc41cc0ceb.png',NULL,'',0,0,NULL,NULL,1,'2026-06-20 20:03:28'),
(2,'Home Banner — Below Hero','below_hero','/assets/uploads/up_fc1cf20d52b02cfd.png',NULL,'https://example.com',0,0,NULL,NULL,1,'2026-06-20 20:03:28'),
(3,'Sidebar Box','sidebar_300x250','/assets/uploads/up_57f4c37842fed1c7.png',NULL,'',0,0,NULL,NULL,1,'2026-06-20 20:03:28'),
(4,'Above-Footer Banner','footer','/assets/uploads/up_fc1cf20d52b02cfd.png',NULL,'https://example.com',0,0,NULL,NULL,1,'2026-06-20 20:03:28'),
(10,'Home Banner 3','home_mid_3','/assets/uploads/up_af8806bc41cc0ceb.png',NULL,'',0,0,NULL,NULL,1,'2026-06-22 07:40:26');
/*!40000 ALTER TABLE `advertisements` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `article_category`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `article_category` (
  `article_id` bigint(20) unsigned NOT NULL,
  `category_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`article_id`,`category_id`),
  KEY `idx_cat` (`category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `article_category` DISABLE KEYS */;
/*!40000 ALTER TABLE `article_category` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `article_tag`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `article_tag` (
  `article_id` bigint(20) unsigned NOT NULL,
  `tag_id` bigint(20) unsigned NOT NULL,
  PRIMARY KEY (`article_id`,`tag_id`),
  KEY `fk_at_tag` (`tag_id`),
  CONSTRAINT `fk_at_article` FOREIGN KEY (`article_id`) REFERENCES `articles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_at_tag` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `article_tag` DISABLE KEYS */;
/*!40000 ALTER TABLE `article_tag` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `articles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `articles` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(255) NOT NULL,
  `slug` varchar(280) NOT NULL,
  `subtitle` varchar(300) DEFAULT NULL,
  `content` longtext NOT NULL,
  `featured_image` varchar(255) DEFAULT NULL,
  `image_caption` varchar(255) DEFAULT NULL,
  `category_id` bigint(20) unsigned NOT NULL,
  `author_id` bigint(20) unsigned NOT NULL,
  `type` enum('article','video','photo','web_story','live_blog') NOT NULL DEFAULT 'article',
  `status` enum('draft','pending','published','scheduled','trash') NOT NULL DEFAULT 'draft',
  `is_breaking` tinyint(1) DEFAULT 0,
  `is_featured` tinyint(1) DEFAULT 0,
  `is_trending` tinyint(1) DEFAULT 0,
  `views` bigint(20) unsigned DEFAULT 0,
  `likes` bigint(20) unsigned DEFAULT 0,
  `shares` bigint(20) unsigned NOT NULL DEFAULT 0,
  `comment_count` int(10) unsigned DEFAULT 0,
  `reading_time` smallint(6) DEFAULT 1,
  `video_url` varchar(255) DEFAULT NULL,
  `source` varchar(120) DEFAULT NULL,
  `meta_title` varchar(200) DEFAULT NULL,
  `meta_desc` varchar(300) DEFAULT NULL,
  `meta_keywords` varchar(255) DEFAULT NULL,
  `og_image` varchar(255) DEFAULT NULL,
  `canonical_url` varchar(255) DEFAULT NULL,
  `published_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `fk_art_author` (`author_id`),
  KEY `idx_status_pub` (`status`,`published_at`),
  KEY `idx_category` (`category_id`),
  KEY `idx_flags` (`is_breaking`,`is_featured`,`is_trending`),
  FULLTEXT KEY `ft_search` (`title`,`subtitle`,`content`),
  CONSTRAINT `fk_art_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`),
  CONSTRAINT `fk_art_cat` FOREIGN KEY (`category_id`) REFERENCES `categories` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `categories`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `categories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `description` varchar(255) DEFAULT NULL,
  `color` varchar(9) DEFAULT '#d11a2a',
  `icon` varchar(60) DEFAULT NULL,
  `position` int(11) DEFAULT 0,
  `is_active` tinyint(1) DEFAULT 1,
  `show_in_menu` tinyint(1) DEFAULT 1,
  `meta_title` varchar(180) DEFAULT NULL,
  `meta_desc` varchar(255) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`),
  KEY `idx_slug` (`slug`),
  KEY `idx_parent` (`parent_id`),
  CONSTRAINT `fk_cat_parent` FOREIGN KEY (`parent_id`) REFERENCES `categories` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=24 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `categories` DISABLE KEYS */;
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
/*!40000 ALTER TABLE `categories` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `comments`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `comments` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `article_id` bigint(20) unsigned NOT NULL,
  `parent_id` bigint(20) unsigned DEFAULT NULL,
  `user_id` bigint(20) unsigned DEFAULT NULL,
  `guest_name` varchar(120) DEFAULT NULL,
  `guest_email` varchar(160) DEFAULT NULL,
  `body` text NOT NULL,
  `likes` int(11) DEFAULT 0,
  `status` enum('pending','approved','spam','trash') NOT NULL DEFAULT 'pending',
  `ip_address` varchar(45) DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_cm_parent` (`parent_id`),
  KEY `idx_article_status` (`article_id`,`status`),
  CONSTRAINT `fk_cm_article` FOREIGN KEY (`article_id`) REFERENCES `articles` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_cm_parent` FOREIGN KEY (`parent_id`) REFERENCES `comments` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `comments` DISABLE KEYS */;
/*!40000 ALTER TABLE `comments` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `contact_messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `contact_messages` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `email` varchar(160) NOT NULL,
  `subject` varchar(200) NOT NULL DEFAULT '',
  `body` text NOT NULL,
  `is_read` tinyint(1) NOT NULL DEFAULT 0,
  `ip` varchar(45) NOT NULL DEFAULT '',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `contact_messages` DISABLE KEYS */;
/*!40000 ALTER TABLE `contact_messages` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `login_attempts`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `login_attempts` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `ip` varchar(45) NOT NULL DEFAULT '',
  `identifier` varchar(160) NOT NULL DEFAULT '',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `idx_ip` (`ip`,`created_at`),
  KEY `idx_identifier` (`identifier`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=18 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `login_attempts` DISABLE KEYS */;
/*!40000 ALTER TABLE `login_attempts` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `media`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `media` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `url` varchar(255) NOT NULL,
  `type` enum('image','video','audio','doc') DEFAULT 'image',
  `alt_text` varchar(255) DEFAULT NULL,
  `caption` varchar(255) DEFAULT NULL,
  `width` int(11) DEFAULT NULL,
  `height` int(11) DEFAULT NULL,
  `size_kb` int(11) DEFAULT NULL,
  `uploaded_by` bigint(20) unsigned DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`),
  KEY `fk_media_user` (`uploaded_by`),
  CONSTRAINT `fk_media_user` FOREIGN KEY (`uploaded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=26 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `media` DISABLE KEYS */;
/*!40000 ALTER TABLE `media` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `pages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `pages` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(100) NOT NULL,
  `title` varchar(160) NOT NULL,
  `meta_desc` varchar(255) NOT NULL DEFAULT '',
  `body` mediumtext DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `pages` DISABLE KEYS */;
INSERT INTO `pages` VALUES
(1,'about-us','About Us','About Blue Tick News — an independent English news portal covering India and the world.','<h2>Who we are</h2><p>Blue Tick News is an independent digital news organisation covering India and the world. We report on politics, business, sports, entertainment, technology, health and more — with a commitment to speed, accuracy and fairness.</p><h2>Our mission</h2><p>We believe credible information is a public good. Our mission is to bring every major story to our readers clearly and without bias, so they can make sense of a fast-changing world.</p><h2>Our values</h2><ul><li><strong>Accuracy:</strong> we verify before we publish.</li><li><strong>Independence:</strong> our newsroom is free from outside influence.</li><li><strong>Fairness:</strong> we present multiple sides of a story.</li><li><strong>Accountability:</strong> we correct mistakes openly.</li></ul><p>Have a tip or feedback? Reach us through our <a href=\"/contact-us\">Contact</a> page.</p>','2026-06-22 11:06:22'),
(2,'privacy-policy','Privacy Policy','How Blue Tick News collects, uses and protects your personal information.','<p>This Privacy Policy explains how Blue Tick News (\"we\", \"us\") collects, uses and protects information when you use our website.</p><h2>Information we collect</h2><p>We may collect information you provide directly (such as your email when you subscribe or contact us) and information collected automatically (such as your IP address, browser type, pages visited and cookies).</p><h2>How we use information</h2><ul><li>To operate, maintain and improve our website</li><li>To send newsletters and updates you request</li><li>To measure traffic and understand how readers use our content</li><li>To display relevant advertising</li></ul><h2>Cookies</h2><p>We use cookies and similar technologies as described in our <a href=\"/cookie-policy\">Cookie Policy</a>. You can control cookies through your browser settings.</p><h2>Your rights</h2><p>You may request access to, correction of, or deletion of your personal data by contacting us at blueticknews@gmail.com.</p><h2>Changes</h2><p>We may update this policy from time to time. Continued use of the site after changes constitutes acceptance of the revised policy.</p>','2026-06-22 11:06:22'),
(3,'terms-of-use','Terms of Use','The terms and conditions governing your use of Blue Tick News website.','<p>By accessing and using Blue Tick News, you agree to these Terms of Use. Please read them carefully.</p><h2>Use of content</h2><p>All content on this site is the property of Blue Tick News or its licensors and is protected by copyright. You may share links to our articles, but you may not reproduce, republish or redistribute our content without permission.</p><h2>User conduct</h2><p>You agree not to misuse the site, attempt to disrupt its operation, post unlawful or abusive material, or infringe the rights of others.</p><h2>Accuracy of content</h2><p>We strive for accuracy but do not warrant that all content is complete, current or error-free. See our <a href=\"/disclaimer\">Disclaimer</a> for more.</p><h2>Limitation of liability</h2><p>Blue Tick News is not liable for any loss or damage arising from your use of, or reliance on, content published on this site.</p><h2>Changes</h2><p>We may revise these terms at any time. Your continued use of the site indicates acceptance of the current terms.</p>','2026-06-22 11:06:22'),
(4,'cookie-policy','Cookie Policy','How and why Blue Tick News uses cookies, and how you can control them.','<p>This Cookie Policy explains how Blue Tick News uses cookies and similar technologies on our website.</p><h2>What are cookies?</h2><p>Cookies are small text files stored on your device that help websites remember your preferences and understand how you use them.</p><h2>Types of cookies we use</h2><ul><li><strong>Essential cookies</strong> — required for the site to function.</li><li><strong>Analytics cookies</strong> — help us measure traffic and improve content.</li><li><strong>Advertising cookies</strong> — used to show relevant ads.</li></ul><h2>Managing cookies</h2><p>You can accept or refuse cookies through your browser settings. Disabling some cookies may affect how parts of the site work.</p>','2026-06-22 11:06:22'),
(5,'disclaimer','Disclaimer','Important information about the accuracy of content and external links on Blue Tick News.','<h2>General</h2><p>The information on Blue Tick News is provided for general informational purposes only. While we make every effort to keep it accurate and up to date, we make no representations or warranties of any kind about its completeness, accuracy or reliability.</p><h2>External links</h2><p>Our site may contain links to external websites that are not operated by us. We have no control over their content and accept no responsibility for them.</p><h2>No liability</h2><p>Any reliance you place on information from this site is strictly at your own risk. Blue Tick News will not be liable for any loss or damage arising from its use.</p><h2>Professional advice</h2><p>Nothing on this site constitutes professional, legal, financial or medical advice. Please consult a qualified professional where appropriate.</p>','2026-06-22 11:06:22'),
(6,'advertise','Advertise With Us','Reach engaged readers across India with display, native and newsletter advertising on Blue Tick News.','<h2>Advertise with Blue Tick News</h2><p>Reach a large, engaged audience of readers across India and beyond. We offer a range of advertising solutions designed to deliver real results for your brand.</p><h2>What we offer</h2><ul><li>Display banners — leaderboard, in-article and sidebar placements</li><li>Sponsored content and native articles</li><li>Homepage takeovers and category sponsorships</li><li>Newsletter and video placements</li></ul><p>To request our media kit and rates, write to <strong>blueticknews@gmail.com</strong> or use our <a href=\"/contact-us\">Contact</a> page.</p>','2026-06-22 11:06:22'),
(7,'contact-us','Contact Us','Get in touch with Blue Tick News — news tips, feedback, advertising and general enquiries.','<h2>Get in touch</h2><p>We would love to hear from you — whether it is a news tip, feedback on our coverage, a correction, or a partnership enquiry.</p><ul><li><strong>Newsroom / tips:</strong> blueticknews@gmail.com</li><li><strong>Advertising:</strong> blueticknews@gmail.com</li><li><strong>General:</strong> blueticknews@gmail.com</li></ul><p>For advertising opportunities, see our <a href=\"/advertise\">Advertise With Us</a> page.</p>','2026-06-22 11:06:22');
/*!40000 ALTER TABLE `pages` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `settings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `settings` (
  `setting_key` varchar(80) NOT NULL,
  `setting_value` text DEFAULT NULL,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `settings` DISABLE KEYS */;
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
('youtube_live_id','');
/*!40000 ALTER TABLE `settings` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `tags`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tags` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `slug` varchar(120) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `tags` DISABLE KEYS */;
/*!40000 ALTER TABLE `tags` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `team_members`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `team_members` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `slug` varchar(140) NOT NULL,
  `designation` varchar(140) DEFAULT NULL,
  `bio` text DEFAULT NULL,
  `photo` varchar(255) DEFAULT NULL,
  `email` varchar(160) DEFAULT NULL,
  `social_twitter` varchar(200) DEFAULT NULL,
  `social_facebook` varchar(200) DEFAULT NULL,
  `social_instagram` varchar(200) DEFAULT NULL,
  `social_linkedin` varchar(200) DEFAULT NULL,
  `social_youtube` varchar(200) DEFAULT NULL,
  `social_website` varchar(200) DEFAULT NULL,
  `user_username` varchar(80) DEFAULT NULL,
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `status` enum('active','inactive') NOT NULL DEFAULT 'active',
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_slug` (`slug`),
  KEY `idx_status_sort` (`status`,`sort_order`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `team_members` DISABLE KEYS */;
/*!40000 ALTER TABLE `team_members` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `tv_schedule`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tv_schedule` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(160) NOT NULL,
  `time_label` varchar(60) NOT NULL DEFAULT '',
  `image` varchar(255) NOT NULL DEFAULT '',
  `sort_order` int(11) NOT NULL DEFAULT 0,
  `is_live` tinyint(1) NOT NULL DEFAULT 0,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `tv_schedule` DISABLE KEYS */;
/*!40000 ALTER TABLE `tv_schedule` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
DROP TABLE IF EXISTS `web_stories`;
CREATE TABLE `web_stories` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `title` varchar(200) NOT NULL,
  `slug` varchar(220) NOT NULL,
  `sub` varchar(200) DEFAULT NULL,
  `cover_image` varchar(255) DEFAULT NULL,
  `slides` longtext NOT NULL,
  `status` enum('draft','published') NOT NULL DEFAULT 'draft',
  `is_featured` tinyint(1) NOT NULL DEFAULT 0,
  `position` int(11) NOT NULL DEFAULT 0,
  `meta_title` varchar(200) DEFAULT NULL,
  `meta_desc` varchar(255) DEFAULT NULL,
  `views` bigint(20) unsigned NOT NULL DEFAULT 0,
  `published_at` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_slug` (`slug`),
  KEY `idx_status_pub` (`status`,`published_at`),
  KEY `idx_featured` (`is_featured`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(120) NOT NULL,
  `email` varchar(160) NOT NULL,
  `username` varchar(80) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `role` enum('admin','editor','reporter','author','subscriber') NOT NULL DEFAULT 'subscriber',
  `avatar` varchar(255) DEFAULT NULL,
  `bio` text DEFAULT NULL,
  `designation` varchar(120) DEFAULT NULL,
  `social_twitter` varchar(160) DEFAULT NULL,
  `social_fb` varchar(160) DEFAULT NULL,
  `status` enum('active','suspended') NOT NULL DEFAULT 'active',
  `last_login` datetime DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`),
  UNIQUE KEY `username` (`username`),
  KEY `idx_role` (`role`)
) ENGINE=InnoDB AUTO_INCREMENT=49 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;

SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
/*!40000 ALTER TABLE `users` DISABLE KEYS */;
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
/*!40000 ALTER TABLE `users` ENABLE KEYS */;
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

