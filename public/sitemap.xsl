<?xml version="1.0" encoding="UTF-8"?>
<!-- Shows sitemap.xml as a readable table in browsers. Search engines read the XML and ignore this. -->
<xsl:stylesheet version="1.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:sitemap="http://www.sitemaps.org/schemas/sitemap/0.9"
    xmlns:xhtml="http://www.w3.org/1999/xhtml"
    exclude-result-prefixes="sitemap xhtml">
    <xsl:output method="html" encoding="UTF-8" indent="yes"/>

    <xsl:template match="/">
        <html lang="en">
            <head>
                <meta charset="UTF-8"/>
                <meta name="viewport" content="width=device-width, initial-scale=1"/>
                <meta name="robots" content="noindex"/>
                <title>Sitemap - MAWIE</title>
                <style>
                    :root { color-scheme: light dark; --bg: #fff; --fg: #1f2328; --muted: #656d76; --line: #d8dee4; --head: #f6f8fa; --link: #0b5cad; }
                    @media (prefers-color-scheme: dark) { :root { --bg: #0d1117; --fg: #e6edf3; --muted: #8d96a0; --line: #30363d; --head: #161b22; --link: #4c9aff; } }
                    body { margin: 0; padding: 24px 16px; background: var(--bg); color: var(--fg); font: 14px/1.5 system-ui, -apple-system, "Segoe UI", sans-serif; }
                    main { max-width: 1100px; margin: 0 auto; }
                    h1 { font-size: 22px; margin: 0 0 4px; }
                    p { margin: 0 0 20px; color: var(--muted); }
                    .table { overflow-x: auto; border: 1px solid var(--line); border-radius: 8px; }
                    table { width: 100%; border-collapse: collapse; }
                    th, td { padding: 8px 12px; text-align: left; border-bottom: 1px solid var(--line); white-space: nowrap; }
                    th { background: var(--head); font-weight: 600; }
                    tr:last-child td { border-bottom: 0; }
                    td.url { white-space: normal; word-break: break-all; }
                    a { color: var(--link); text-decoration: none; }
                    a:hover { text-decoration: underline; }
                    .lang { display: inline-block; min-width: 28px; padding: 0 6px; border: 1px solid var(--line); border-radius: 10px; font-size: 12px; text-align: center; color: var(--muted); }
                </style>
            </head>
            <body>
                <main>
                    <h1>Sitemap</h1>
                    <p>
                        <xsl:value-of select="count(sitemap:urlset/sitemap:url)"/> pages on afghanwomeninexile.org, in English and Dari. This file is for search engines; it is shown here as a table for convenience.
                    </p>
                    <div class="table">
                        <table>
                            <thead>
                                <tr>
                                    <th>Page</th>
                                    <th>Language</th>
                                    <th>Last updated</th>
                                    <th>Priority</th>
                                </tr>
                            </thead>
                            <tbody>
                                <xsl:for-each select="sitemap:urlset/sitemap:url">
                                    <tr>
                                        <td class="url"><a href="{sitemap:loc}"><xsl:value-of select="sitemap:loc"/></a></td>
                                        <td>
                                            <span class="lang">
                                                <xsl:choose>
                                                    <xsl:when test="xhtml:link[@hreflang='fa-AF']/@href = sitemap:loc">fa</xsl:when>
                                                    <xsl:otherwise>en</xsl:otherwise>
                                                </xsl:choose>
                                            </span>
                                        </td>
                                        <td><xsl:value-of select="substring(sitemap:lastmod, 1, 10)"/></td>
                                        <td><xsl:value-of select="sitemap:priority"/></td>
                                    </tr>
                                </xsl:for-each>
                            </tbody>
                        </table>
                    </div>
                </main>
            </body>
        </html>
    </xsl:template>
</xsl:stylesheet>
