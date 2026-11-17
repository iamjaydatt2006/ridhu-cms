-- ============================================================================
--  BHARAT VISTAAR  •  Hindi News Portal — MySQL Database Schema
--  Engine: InnoDB | Charset: utf8mb4 (full Hindi/Unicode + emoji support)
--  File:   database/schema.sql
-- ============================================================================
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE DATABASE IF NOT EXISTS blueticknews
  CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE blueticknews;

-- ----------------------------------------------------------------------------
-- 1. USERS / REPORTERS / ADMIN  (roles: admin, editor, reporter, author)
-- ----------------------------------------------------------------------------
CREATE TABLE users (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name           VARCHAR(120)  NOT NULL,
  email          VARCHAR(160)  NOT NULL UNIQUE,
  username       VARCHAR(80)   NOT NULL UNIQUE,
  password_hash  VARCHAR(255)  NOT NULL,
  role           ENUM('admin','editor','reporter','author') NOT NULL DEFAULT 'author',
  avatar         VARCHAR(255)  DEFAULT NULL,
  bio            TEXT          DEFAULT NULL,
  designation    VARCHAR(120)  DEFAULT NULL,         -- e.g. "वरिष्ठ संवाददाता"
  social_twitter VARCHAR(160)  DEFAULT NULL,
  social_fb      VARCHAR(160)  DEFAULT NULL,
  status         ENUM('active','suspended') NOT NULL DEFAULT 'active',
  last_login     DATETIME      DEFAULT NULL,
  created_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_role (role)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 1b. TEAM MEMBERS  (public "Our Team" page — managed from Admin → Team)
--     Independent of `users` so non-login staff can be listed with their socials.
-- ----------------------------------------------------------------------------
CREATE TABLE team_members (
  id               BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(120)  NOT NULL,
  slug             VARCHAR(140)  NOT NULL,
  designation      VARCHAR(140)  DEFAULT NULL,         -- e.g. "Editor-in-Chief"
  bio              TEXT          DEFAULT NULL,
  photo            VARCHAR(255)  DEFAULT NULL,
  email            VARCHAR(160)  DEFAULT NULL,
  social_twitter   VARCHAR(200)  DEFAULT NULL,
  social_facebook  VARCHAR(200)  DEFAULT NULL,
  social_instagram VARCHAR(200)  DEFAULT NULL,
  social_linkedin  VARCHAR(200)  DEFAULT NULL,
  social_youtube   VARCHAR(200)  DEFAULT NULL,
  social_website   VARCHAR(200)  DEFAULT NULL,
  user_username    VARCHAR(80)   DEFAULT NULL,         -- optional link to an author profile
  sort_order       INT           NOT NULL DEFAULT 0,
  status           ENUM('active','inactive') NOT NULL DEFAULT 'active',
  created_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  UNIQUE KEY uq_slug (slug),
  INDEX idx_status_sort (status, sort_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 2. CATEGORIES  (self-referencing for sub-categories / state news)
-- ----------------------------------------------------------------------------
CREATE TABLE categories (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  parent_id   BIGINT UNSIGNED DEFAULT NULL,
  name        VARCHAR(120) NOT NULL,                 -- "राष्ट्रीय", "उत्तर प्रदेश"
  slug        VARCHAR(140) NOT NULL UNIQUE,          -- "national", "uttar-pradesh"
  description VARCHAR(255) DEFAULT NULL,
  color       VARCHAR(9)   DEFAULT '#d11a2a',        -- accent color for tag
  icon        VARCHAR(60)  DEFAULT NULL,
  position    INT          DEFAULT 0,                -- menu order
  is_active   TINYINT(1)   DEFAULT 1,
  show_in_menu TINYINT(1)  DEFAULT 1,
  meta_title  VARCHAR(180) DEFAULT NULL,
  meta_desc   VARCHAR(255) DEFAULT NULL,
  created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cat_parent FOREIGN KEY (parent_id) REFERENCES categories(id) ON DELETE SET NULL,
  INDEX idx_slug (slug), INDEX idx_parent (parent_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 3. ARTICLES / POSTS
-- ----------------------------------------------------------------------------
CREATE TABLE articles (
  id             BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title          VARCHAR(255) NOT NULL,
  slug           VARCHAR(280) NOT NULL UNIQUE,
  subtitle       VARCHAR(300) DEFAULT NULL,          -- excerpt / sub-heading
  content        LONGTEXT     NOT NULL,
  featured_image VARCHAR(255) DEFAULT NULL,
  image_caption  VARCHAR(255) DEFAULT NULL,
  category_id    BIGINT UNSIGNED NOT NULL,
  author_id      BIGINT UNSIGNED NOT NULL,
  type           ENUM('article','video','photo','web_story','live_blog') NOT NULL DEFAULT 'article',
  status         ENUM('draft','pending','published','scheduled','trash') NOT NULL DEFAULT 'draft',
  is_breaking    TINYINT(1)  DEFAULT 0,
  is_featured    TINYINT(1)  DEFAULT 0,              -- hero / editor's pick
  is_trending    TINYINT(1)  DEFAULT 0,
  views          BIGINT UNSIGNED DEFAULT 0,
  likes          BIGINT UNSIGNED DEFAULT 0,
  comment_count  INT UNSIGNED    DEFAULT 0,          -- denormalised approved-comment count
  reading_time   SMALLINT    DEFAULT 1,              -- minutes
  video_url      VARCHAR(255) DEFAULT NULL,
  source         VARCHAR(120) DEFAULT NULL,          -- "नई दिल्ली" dateline
  -- SEO fields
  meta_title     VARCHAR(200) DEFAULT NULL,
  meta_desc      VARCHAR(300) DEFAULT NULL,
  meta_keywords  VARCHAR(255) DEFAULT NULL,
  og_image       VARCHAR(255) DEFAULT NULL,
  canonical_url  VARCHAR(255) DEFAULT NULL,
  published_at   DATETIME     DEFAULT NULL,
  created_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_art_cat    FOREIGN KEY (category_id) REFERENCES categories(id),
  CONSTRAINT fk_art_author FOREIGN KEY (author_id)   REFERENCES users(id),
  INDEX idx_status_pub (status, published_at),
  INDEX idx_category (category_id),
  INDEX idx_flags (is_breaking, is_featured, is_trending),
  FULLTEXT KEY ft_search (title, subtitle, content)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 4. TAGS  +  article_tag pivot (many-to-many)
-- ----------------------------------------------------------------------------
CREATE TABLE tags (
  id   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL,
  slug VARCHAR(120) NOT NULL UNIQUE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE article_tag (
  article_id BIGINT UNSIGNED NOT NULL,
  tag_id     BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (article_id, tag_id),
  CONSTRAINT fk_at_article FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE,
  CONSTRAINT fk_at_tag     FOREIGN KEY (tag_id)     REFERENCES tags(id)     ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 5. COMMENTS  (threaded via parent_id, with moderation)
-- ----------------------------------------------------------------------------
CREATE TABLE comments (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  article_id  BIGINT UNSIGNED NOT NULL,
  parent_id   BIGINT UNSIGNED DEFAULT NULL,
  user_id     BIGINT UNSIGNED DEFAULT NULL,          -- NULL = guest
  guest_name  VARCHAR(120) DEFAULT NULL,
  guest_email VARCHAR(160) DEFAULT NULL,
  body        TEXT NOT NULL,
  likes       INT DEFAULT 0,
  status      ENUM('pending','approved','spam','trash') NOT NULL DEFAULT 'pending',
  ip_address  VARCHAR(45) DEFAULT NULL,
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_cm_article FOREIGN KEY (article_id) REFERENCES articles(id) ON DELETE CASCADE,
  CONSTRAINT fk_cm_parent  FOREIGN KEY (parent_id)  REFERENCES comments(id) ON DELETE CASCADE,
  INDEX idx_article_status (article_id, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 6. MEDIA LIBRARY
-- ----------------------------------------------------------------------------
CREATE TABLE media (
  id         BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  url        VARCHAR(255) NOT NULL,
  type       ENUM('image','video','audio','doc') DEFAULT 'image',
  alt_text   VARCHAR(255) DEFAULT NULL,
  caption    VARCHAR(255) DEFAULT NULL,
  width      INT DEFAULT NULL,
  height     INT DEFAULT NULL,
  size_kb    INT DEFAULT NULL,
  uploaded_by BIGINT UNSIGNED DEFAULT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_media_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 7. ADVERTISEMENTS  (ad manager)
-- ----------------------------------------------------------------------------
CREATE TABLE advertisements (
  id          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  title       VARCHAR(150) NOT NULL,
  placement   ENUM('header_leaderboard','sidebar_300x250','sidebar_300x600',
                   'in_article','below_hero','footer','sticky_mobile') NOT NULL,
  image       VARCHAR(255) DEFAULT NULL,
  html_code   TEXT DEFAULT NULL,                     -- AdSense / custom script
  target_url  VARCHAR(255) DEFAULT NULL,
  impressions BIGINT UNSIGNED DEFAULT 0,
  clicks      BIGINT UNSIGNED DEFAULT 0,
  start_date  DATE DEFAULT NULL,
  end_date    DATE DEFAULT NULL,
  is_active   TINYINT(1) DEFAULT 1,
  created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_placement (placement, is_active)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ----------------------------------------------------------------------------
-- 8. SITE SETTINGS  (key-value, for SEO + general config)
-- ----------------------------------------------------------------------------
CREATE TABLE settings (
  setting_key   VARCHAR(80) PRIMARY KEY,
  setting_value TEXT DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ============================================================================
--  SEED DATA
-- ============================================================================
-- Users. Default admin login → username: admin  password: Admin@12345
-- IMPORTANT: change this password immediately after first login.
INSERT INTO users (name, email, username, password_hash, role, designation, bio) VALUES
('Editorial Team', 'admin@blueticknews.com', 'admin', '$2y$10$Q7S6v4A/K6lOPu1QD/o1g.nXfe6qN23.q76f7Gw3NzVas89ZLE/O6', 'admin', 'Administrator', 'Blue Tick News editorial desk.'),
('Rahul Verma', 'rahul@blueticknews.com', 'rahul', '$2y$10$Q7S6v4A/K6lOPu1QD/o1g.nXfe6qN23.q76f7Gw3NzVas89ZLE/O6', 'reporter', 'Senior Correspondent', 'Covers national affairs and policy.'),
('Neha Gupta', 'neha@blueticknews.com', 'neha', '$2y$10$Q7S6v4A/K6lOPu1QD/o1g.nXfe6qN23.q76f7Gw3NzVas89ZLE/O6', 'author', 'Business Desk', 'Writes on markets, economy and technology.');

INSERT INTO categories (name, slug, color, position) VALUES
('India','india','#d11a2a',1),
('World','world','#0891b2',2),
('Politics','politics','#6d28d9',3),
('Business','business','#0d9488',4),
('Sports','sports','#ea580c',5),
('Entertainment','entertainment','#db2777',6),
('Technology','technology','#c40000',7),
('Health','health','#16a34a',8),
('Education','education','#0ea5e9',9),
('Lifestyle','lifestyle','#7c3aed',10),
('Crime','crime','#b91c1c',11);

INSERT INTO settings (setting_key, setting_value) VALUES
('site_name','Blue Tick News'),
('site_tagline','Every big story. The truth, only the truth.'),
('default_meta_desc','Latest news from India and the world — politics, business, sports, entertainment, tech and education.'),
('og_default_image','https://blueticknews.com/assets/img/og-cover.jpg'),
('posts_per_page','12'),
('comments_moderation','1'),
('footer_about','Blue Tick News is an independent news portal bringing you every big story from India and the world — fast, fair and credible. The truth, only the truth.'),
('social_facebook','https://www.facebook.com/profile.php?id=61596087830212'),
('social_x','https://x.com/Bharatvistaar'),
('social_youtube',''),
('social_instagram','https://www.instagram.com/bharatvistaarnews'),
('social_whatsapp','#'),
('contact_email','blueticknews@gmail.com'),
('contact_ads_email','blueticknews@gmail.com'),
('contact_general_email','blueticknews@gmail.com'),
('contact_phone',''),
('contact_address','');



SET FOREIGN_KEY_CHECKS = 1;
-- ============================================================================
--  Common queries (reference)
-- ============================================================================
-- Latest published:   SELECT * FROM articles WHERE status='published' ORDER BY published_at DESC LIMIT 12;
-- Most read (7 days):  SELECT * FROM articles WHERE status='published' AND published_at > NOW()-INTERVAL 7 DAY ORDER BY views DESC LIMIT 5;
-- Breaking ticker:     SELECT id,title,slug FROM articles WHERE is_breaking=1 AND status='published' ORDER BY published_at DESC LIMIT 6;
-- Full-text search:    SELECT * FROM articles WHERE MATCH(title,subtitle,content) AGAINST('+बजट' IN BOOLEAN MODE) AND status='published';
