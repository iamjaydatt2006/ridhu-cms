<?php

declare(strict_types=1);

/**
 * /sitemap.xsl: presentation for every sitemap file (index, URL sets, image, video and Google News
 * extensions). It only formats what is in the XML; crawlers ignore it. Browsers without XSLT
 * (Chrome 158 and later) show the plain XML, whose header comment links to the HTML view at /sitemap/.
 */
define('NO_SESSION', true);
require __DIR__ . '/includes/bootstrap.php';

use App\Seo;

$x      = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
$site   = $x(Seo::siteName());
$origin = $x(Seo::origin());
$view   = $x(Seo::origin() . '/sitemap/');

header('Content-Type: application/xslt+xml; charset=UTF-8');
header('Cache-Control: public, max-age=3600');
header('X-Robots-Tag: noindex');
echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
?>
<xsl:stylesheet version="1.0"
  xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
  xmlns:s="http://www.sitemaps.org/schemas/sitemap/0.9"
  xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"
  xmlns:video="http://www.google.com/schemas/sitemap-video/1.1"
  xmlns:news="http://www.google.com/schemas/sitemap-news/0.9"
  exclude-result-prefixes="s image video news">

  <xsl:output method="html" encoding="UTF-8" indent="yes" doctype-system="about:legacy-compat"/>

  <xsl:variable name="type" select="normalize-space(/processing-instruction('ridhu-type'))"/>
  <xsl:variable name="generated" select="normalize-space(/processing-instruction('ridhu-generated'))"/>
  <xsl:variable name="origin" select="'<?= $origin ?>'"/>

  <!-- Readable label for a sitemap type / file name -->
  <xsl:template name="label">
    <xsl:param name="t"/>
    <xsl:choose>
      <xsl:when test="$t = 'index'">Sitemap index</xsl:when>
      <xsl:when test="starts-with($t, 'post')">Articles</xsl:when>
      <xsl:when test="starts-with($t, 'page')">Pages</xsl:when>
      <xsl:when test="starts-with($t, 'category')">Categories</xsl:when>
      <xsl:when test="starts-with($t, 'tag')">Tags</xsl:when>
      <xsl:when test="starts-with($t, 'author')">Authors</xsl:when>
      <xsl:when test="starts-with($t, 'story')">Web stories</xsl:when>
      <xsl:when test="starts-with($t, 'image')">Images</xsl:when>
      <xsl:when test="starts-with($t, 'video')">Videos</xsl:when>
      <xsl:when test="starts-with($t, 'news')">Google News</xsl:when>
      <xsl:otherwise>Sitemap</xsl:otherwise>
    </xsl:choose>
  </xsl:template>

  <!-- 2026-11-18T10:30:00+05:30  ->  2026-11-18 10:30 (+05:30) -->
  <xsl:template name="date">
    <xsl:param name="d"/>
    <xsl:choose>
      <xsl:when test="string-length($d) &gt;= 16">
        <time datetime="{$d}"><xsl:value-of select="substring($d, 1, 10)"/><xsl:text> </xsl:text><xsl:value-of select="substring($d, 12, 5)"/>
          <xsl:if test="string-length($d) &gt; 19"><span class="tz"><xsl:text> </xsl:text><xsl:value-of select="substring($d, 20)"/></span></xsl:if></time>
      </xsl:when>
      <xsl:when test="$d != ''"><time datetime="{$d}"><xsl:value-of select="$d"/></time></xsl:when>
      <xsl:otherwise><span class="na">—</span></xsl:otherwise>
    </xsl:choose>
  </xsl:template>

  <xsl:template match="/">
    <xsl:variable name="label"><xsl:call-template name="label"><xsl:with-param name="t" select="$type"/></xsl:call-template></xsl:variable>
    <html lang="<?= $x(App\Seo::lang()) ?>">
      <head>
        <meta charset="utf-8"/>
        <meta name="viewport" content="width=device-width, initial-scale=1"/>
        <meta name="robots" content="noindex, follow"/>
        <title><xsl:value-of select="$label"/> — <?= $site ?> XML sitemap</title>
        <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin="anonymous"/>
        <link rel="stylesheet" href="<?= $x(sitemap_font_href()) ?>"/>
        <style><?= sitemap_css() /* shared with /sitemap/ (includes/helpers.php) */ ?></style>
      </head>
      <body>
        <a class="skip" href="#main">Skip to main content</a>
        <header class="hd">
          <div class="wrap">
            <?= sitemap_brand(true) /* logo when configured, otherwise the name: never both */ ?>
          </div>
        </header>
        <main class="wrap" id="main" tabindex="-1">
          <section class="intro">
            <h1 class="ttl"><xsl:value-of select="$label"/><xsl:if test="$type != 'index'"> sitemap</xsl:if></h1>
            <p>This is an XML sitemap for search engines. It lists the public pages of <a href="{$origin}/"><xsl:value-of select="$origin"/></a> so they can be found and indexed. <a href="<?= $view ?>">HTML view</a></p>
            <dl class="meta">
              <div><dt>Website</dt><dd><a href="{$origin}/"><xsl:value-of select="substring-after($origin, '://')"/></a></dd></div>
              <div><dt>Sitemap type</dt><dd><xsl:value-of select="$label"/></dd></div>
              <div><dt>Generated</dt><dd><xsl:call-template name="date"><xsl:with-param name="d" select="$generated"/></xsl:call-template></dd></div>
              <xsl:choose>
                <xsl:when test="s:sitemapindex">
                  <div><dt>Sitemap files</dt><dd><xsl:value-of select="count(s:sitemapindex/s:sitemap)"/></dd></div>
                  <div><dt>Listed URLs</dt><dd><xsl:value-of select="format-number(sum(s:sitemapindex/s:sitemap/processing-instruction('ridhu-count')), '#,##0')"/></dd></div>
                </xsl:when>
                <xsl:otherwise>
                  <div><dt>URLs in this file</dt><dd><xsl:value-of select="format-number(count(s:urlset/s:url), '#,##0')"/></dd></div>
                  <xsl:if test="s:urlset/s:url/image:image"><div><dt>Images</dt><dd><xsl:value-of select="format-number(count(s:urlset/s:url/image:image), '#,##0')"/></dd></div></xsl:if>
                </xsl:otherwise>
              </xsl:choose>
            </dl>
            <xsl:if test="$type != 'index'"><a class="back" href="{$origin}/sitemap.xml">&#8592; All sitemaps</a></xsl:if>
          </section>
          <xsl:apply-templates select="s:sitemapindex|s:urlset"/>
        </main>
        <footer class="ft">
          <div class="wrap">
            <p>Follows the <a href="https://www.sitemaps.org/protocol.html" rel="noopener">sitemaps.org protocol</a>. Search engines read the XML; this page is only a presentation of it.</p>
          </div>
        </footer>
      </body>
    </html>
  </xsl:template>

  <!-- ===== sitemap index ===== -->
  <xsl:template match="s:sitemapindex">
    <div class="tbl" role="region" aria-label="Sitemap files" tabindex="0">
    <table>
      <caption><xsl:value-of select="count(s:sitemap)"/> sitemap files</caption>
      <thead><tr><th scope="col" class="n">#</th><th scope="col" class="u">Sitemap</th><th scope="col" class="d">Last modified</th><th scope="col" class="c">URLs / description</th></tr></thead>
      <tbody>
        <xsl:for-each select="s:sitemap">
          <xsl:variable name="file" select="substring-after(s:loc, concat($origin, '/'))"/>
          <tr>
            <td class="n"><xsl:value-of select="position()"/></td>
            <td class="u"><a href="{s:loc}"><xsl:value-of select="s:loc"/></a></td>
            <td class="d"><xsl:call-template name="date"><xsl:with-param name="d" select="s:lastmod"/></xsl:call-template></td>
            <td class="c">
              <xsl:if test="processing-instruction('ridhu-count')"><b><xsl:value-of select="format-number(processing-instruction('ridhu-count'), '#,##0')"/></b><xsl:choose><xsl:when test="number(processing-instruction('ridhu-count')) = 1"> URL · </xsl:when><xsl:otherwise> URLs · </xsl:otherwise></xsl:choose></xsl:if>
              <xsl:call-template name="label"><xsl:with-param name="t" select="$file"/></xsl:call-template>
            </td>
          </tr>
        </xsl:for-each>
      </tbody>
    </table>
    </div>
  </xsl:template>

  <!-- ===== URL set (plain, image, video, news) ===== -->
  <xsl:template match="s:urlset">
    <xsl:variable name="hasFreq" select="s:url/s:changefreq"/>
    <xsl:variable name="hasPrio" select="s:url/s:priority"/>
    <xsl:variable name="hasMod" select="s:url/s:lastmod"/>
    <div class="tbl" role="region" aria-label="URLs in this sitemap" tabindex="0">
    <table>
      <caption><xsl:value-of select="format-number(count(s:url), '#,##0')"/> URLs</caption>
      <thead>
        <tr>
          <th scope="col" class="n">#</th>
          <th scope="col" class="u">URL</th>
          <xsl:if test="$hasMod"><th scope="col" class="d">Last modified</th></xsl:if>
          <xsl:if test="$hasFreq"><th scope="col" class="d">Change frequency</th></xsl:if>
          <xsl:if test="$hasPrio"><th scope="col" class="d">Priority</th></xsl:if>
          <xsl:if test="s:url/news:news"><th scope="col" class="d">Published</th></xsl:if>
          <xsl:if test="s:url/image:image"><th scope="col" class="c">Images</th></xsl:if>
        </tr>
      </thead>
      <tbody>
        <xsl:for-each select="s:url">
          <tr>
            <td class="n"><xsl:value-of select="position()"/></td>
            <td class="u">
              <a href="{s:loc}"><xsl:value-of select="s:loc"/></a>
              <xsl:if test="news:news">
                <span class="sub"><xsl:value-of select="news:news/news:title"/> · <span class="pill"><xsl:value-of select="news:news/news:publication/news:name"/> · <xsl:value-of select="news:news/news:publication/news:language"/></span></span>
              </xsl:if>
              <xsl:for-each select="video:video">
                <span class="sub"><b>Video:</b><xsl:text> </xsl:text><xsl:value-of select="video:title"/><xsl:if test="video:player_loc"> · <a href="{video:player_loc}" rel="noopener">player</a></xsl:if></span>
              </xsl:for-each>
            </td>
            <xsl:if test="$hasMod"><td class="d"><xsl:call-template name="date"><xsl:with-param name="d" select="s:lastmod"/></xsl:call-template></td></xsl:if>
            <xsl:if test="$hasFreq"><td class="d"><xsl:value-of select="s:changefreq"/></td></xsl:if>
            <xsl:if test="$hasPrio"><td class="d"><xsl:value-of select="s:priority"/></td></xsl:if>
            <xsl:if test="../s:url/news:news"><td class="d"><xsl:call-template name="date"><xsl:with-param name="d" select="news:news/news:publication_date"/></xsl:call-template></td></xsl:if>
            <xsl:if test="../s:url/image:image">
              <td class="c">
                <xsl:value-of select="count(image:image)"/>
                <ul class="imgs">
                  <xsl:for-each select="image:image[position() &lt;= 6]">
                    <li><a href="{image:loc}" rel="noopener" title="{concat(image:title, ' ', image:caption)}"><img src="{image:loc}" alt="{image:caption}" loading="lazy" width="72" height="48"/></a></li>
                  </xsl:for-each>
                </ul>
              </td>
            </xsl:if>
          </tr>
        </xsl:for-each>
      </tbody>
    </table>
    </div>
  </xsl:template>
</xsl:stylesheet>
