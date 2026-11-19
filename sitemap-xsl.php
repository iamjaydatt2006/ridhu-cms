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
$logo   = site_logo() !== '' ? $x(Seo::abs(site_logo())) : '';   // '' = name only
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
    <html lang="en">
      <head>
        <meta charset="utf-8"/>
        <meta name="viewport" content="width=device-width, initial-scale=1"/>
        <meta name="robots" content="noindex, follow"/>
        <title><xsl:value-of select="$label"/> — <?= $site ?> XML sitemap</title>
        <style>
          *{box-sizing:border-box}
          html{-webkit-text-size-adjust:100%}
          body{margin:0;background:#fff;color:#1f1f1f;font:15px/1.55 system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans","Helvetica Neue",Arial,sans-serif;overflow-wrap:anywhere}
          a{color:#1a3e8c;text-decoration:underline;text-underline-offset:.2em;text-decoration-thickness:1px}
          a:hover,a:focus-visible{text-decoration-thickness:2px}
          td a,dd a,.brand{text-decoration:none}
          .skip{position:absolute;left:8px;top:-60px;padding:8px 12px;background:#1f1f1f;color:#fff}.skip:focus{top:8px}
          a:focus-visible{outline:2px solid #1a3e8c;outline-offset:2px}
          .wrap{max-width:1200px;margin:0 auto;padding:0 16px}
          .hd{border-bottom:1px solid #e5e5e5}
          .hd .wrap{display:flex;flex-wrap:wrap;align-items:center;gap:12px 24px;padding-top:20px;padding-bottom:20px}
          .brand{display:flex;align-items:center;gap:12px;min-width:0}
          .brand img{display:block;width:auto;height:30px;max-width:200px}
          .brand b{font-size:15px}
          .ttl{margin:0;font-size:24px;line-height:1.25;font-weight:700;letter-spacing:-.01em}
          .intro{padding:20px 0 4px}
          .intro p{margin:6px 0 0;color:#555;max-width:72ch}
          dl.meta{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:0;margin:20px 0 0;border:1px solid #e5e5e5}
          dl.meta div{padding:10px 14px;border-right:1px solid #e5e5e5;border-bottom:1px solid #e5e5e5;margin:0 -1px -1px 0}
          dl.meta dt{font-size:11px;font-weight:600;letter-spacing:.06em;text-transform:uppercase;color:#595959}
          dl.meta dd{margin:2px 0 0;font-weight:600}
          .back{display:inline-flex;margin-top:16px;font-size:14px}
          table{width:100%;margin:20px 0 32px;border-collapse:collapse;font-size:14px}
          caption{text-align:left;padding:0 0 8px;font-size:13px;color:#555}
          th{padding:10px 12px;border-bottom:2px solid #1f1f1f;text-align:left;font-size:12px;font-weight:600;letter-spacing:.04em;text-transform:uppercase;color:#444;white-space:nowrap}
          td{padding:10px 12px;border-bottom:1px solid #e5e5e5;vertical-align:top}
          tbody tr:hover td{background:#fafafa}
          td.n{width:1%;color:#636363;font-variant-numeric:tabular-nums}
          td.d{white-space:nowrap;font-variant-numeric:tabular-nums}
          .tz{color:#636363}
          .na{color:#636363}
          .sub{display:block;margin-top:4px;font-size:13px;color:#555}
          .imgs{margin:6px 0 0;padding:0;list-style:none;display:flex;flex-wrap:wrap;gap:6px}
          .imgs a{display:block;width:72px;height:48px;border:1px solid #e5e5e5;background:#f5f5f5}
          .imgs img{display:block;width:100%;height:100%;object-fit:cover}
          .pill{display:inline-block;padding:0 6px;border:1px solid #cfcfcf;font-size:12px;color:#444}
          .ft{border-top:1px solid #e5e5e5;padding:16px 0 32px;font-size:13px;color:#595959}
          .ft p{margin:4px 0}
          @media (max-width:767px){
            .ttl{font-size:20px}
            thead{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0)}
            table,tbody,tr,td,caption{display:block;width:100%}
            tr{padding:10px 0;border-bottom:1px solid #e5e5e5}
            td{padding:2px 0;border:0}
            td.n{display:none}
            td[data-label]::before{content:attr(data-label) ": ";font-size:12px;font-weight:600;color:#595959}
            td.u::before{display:none}
            tbody tr:hover td{background:none}
          }
        </style>
      </head>
      <body>
        <a class="skip" href="#main">Skip to main content</a>
        <header class="hd">
          <div class="wrap">
            <a class="brand" href="{$origin}/"><?php if ($logo !== ''): ?><img src="<?= $logo ?>" alt="" height="30"/><?php endif; ?><b><?= $site ?></b></a>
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
    <table>
      <caption><xsl:value-of select="count(s:sitemap)"/> sitemap files</caption>
      <thead><tr><th scope="col">#</th><th scope="col">Sitemap</th><th scope="col">Last modified</th><th scope="col">URLs / description</th></tr></thead>
      <tbody>
        <xsl:for-each select="s:sitemap">
          <xsl:variable name="file" select="substring-after(s:loc, concat($origin, '/'))"/>
          <tr>
            <td class="n"><xsl:value-of select="position()"/></td>
            <td class="u"><a href="{s:loc}"><xsl:value-of select="s:loc"/></a></td>
            <td class="d" data-label="Last modified"><xsl:call-template name="date"><xsl:with-param name="d" select="s:lastmod"/></xsl:call-template></td>
            <td data-label="Contents">
              <xsl:if test="processing-instruction('ridhu-count')"><b><xsl:value-of select="format-number(processing-instruction('ridhu-count'), '#,##0')"/></b><xsl:choose><xsl:when test="number(processing-instruction('ridhu-count')) = 1"> URL · </xsl:when><xsl:otherwise> URLs · </xsl:otherwise></xsl:choose></xsl:if>
              <xsl:call-template name="label"><xsl:with-param name="t" select="$file"/></xsl:call-template>
            </td>
          </tr>
        </xsl:for-each>
      </tbody>
    </table>
  </xsl:template>

  <!-- ===== URL set (plain, image, video, news) ===== -->
  <xsl:template match="s:urlset">
    <xsl:variable name="hasFreq" select="s:url/s:changefreq"/>
    <xsl:variable name="hasPrio" select="s:url/s:priority"/>
    <xsl:variable name="hasMod" select="s:url/s:lastmod"/>
    <table>
      <caption><xsl:value-of select="format-number(count(s:url), '#,##0')"/> URLs</caption>
      <thead>
        <tr>
          <th scope="col">#</th>
          <th scope="col">URL</th>
          <xsl:if test="$hasMod"><th scope="col">Last modified</th></xsl:if>
          <xsl:if test="$hasFreq"><th scope="col">Change frequency</th></xsl:if>
          <xsl:if test="$hasPrio"><th scope="col">Priority</th></xsl:if>
          <xsl:if test="s:url/news:news"><th scope="col">Published</th></xsl:if>
          <xsl:if test="s:url/image:image"><th scope="col">Images</th></xsl:if>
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
            <xsl:if test="$hasMod"><td class="d" data-label="Last modified"><xsl:call-template name="date"><xsl:with-param name="d" select="s:lastmod"/></xsl:call-template></td></xsl:if>
            <xsl:if test="$hasFreq"><td data-label="Change frequency"><xsl:value-of select="s:changefreq"/></td></xsl:if>
            <xsl:if test="$hasPrio"><td data-label="Priority"><xsl:value-of select="s:priority"/></td></xsl:if>
            <xsl:if test="../s:url/news:news"><td class="d" data-label="Published"><xsl:call-template name="date"><xsl:with-param name="d" select="news:news/news:publication_date"/></xsl:call-template></td></xsl:if>
            <xsl:if test="../s:url/image:image">
              <td data-label="Images">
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
  </xsl:template>
</xsl:stylesheet>
