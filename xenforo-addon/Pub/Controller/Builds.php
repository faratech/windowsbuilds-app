<?php

namespace WindowsBuilds\Pub\Controller;

use XF\Pub\Controller\AbstractController;
use XF\Mvc\ParameterBag;

class Builds extends AbstractController
{
    public const VALID_SECTIONS = ['windows11', 'windows10', 'windowsserver', 'edge', 'office365'];
    /** Sections whose builds have permalinks (/builds/<family>/<build>/) and version-line pages. */
    public const WINDOWS_SECTIONS = ['windows11', 'windows10', 'windowsserver'];
    /** Origin of the build-detail bundles (fastapi.service, routers/builds.py). */
    public const DETAIL_API = 'http://127.0.0.1:8000/api/builds';
    /** Windows Help & Support - where "Ask about this build" posts. */
    public const ASK_FORUM_ID = 302;

    /**
     * Route format is `:str<section>/:any<ref>` (routes.xml). The second
     * segment is parsed here, not by the router:
     *   /builds/<family>/                 section index (SPA)
     *   /builds/<family>/<build>/         build permalink, e.g. 26100.9278
     *   /builds/<family>/<tag>/           version line, e.g. 24h2 (server: 2025)
     *   /builds/kb<n>/                    KB alias -> 301 to the build page
     * Anything deeper is a 404 (the .htaccess block still collapses the retired
     * year/month/recent shapes to the section root).
     */
    public function actionIndex(ParameterBag $params)
    {
        // Not "?:" - that reads the section "0" as no section and rendered the landing page at /builds/0/.
        $section = (string) ($params->section ?? '');
        $section = $section === '' ? null : $section;
        $ref = trim((string) ($params->ref ?? ''), '/');

        if ($section !== null && preg_match('/^kb(\d{6,7})$/i', $section, $m))
        {
            return $this->redirectKbAlias($m[1]);
        }

        if ($section === null)
        {
            if ($ref !== '')
            {
                throw $this->exception($this->notFound());
            }
            // Bare /builds/ is a distinct landing page (different canonical/meta).
            return $this->renderBuildsPage('windows11', true);
        }

        // Route matching is case-insensitive but the section identifiers are
        // not: /builds/Windows11/ used to fall through to Windows 11 content
        // under a foreign URL with a windows11 canonical. Canonicalize instead.
        $lower = strtolower($section);
        if (!in_array($lower, self::VALID_SECTIONS, true))
        {
            // Unknown sections are soft-404s (they used to render Windows 11
            // content with HTTP 200 + a mismatched canonical).
            throw $this->exception($this->notFound());
        }

        if ($ref === '')
        {
            if ($lower !== $section)
            {
                return $this->redirectPermanently('/builds/' . $lower . '/');
            }
            return $this->renderBuildsPage($lower);
        }

        if (strpos($ref, '/') !== false || !in_array($lower, self::WINDOWS_SECTIONS, true))
        {
            throw $this->exception($this->notFound());
        }

        if (preg_match('/^\d{4,5}\.\d{1,6}$/', $ref))
        {
            if ($lower !== $section)
            {
                return $this->redirectPermanently('/builds/' . $lower . '/' . $ref . '/');
            }
            return $this->renderBuildPage($lower, $ref);
        }

        $refLower = strtolower($ref);
        if (preg_match('/^(\d{2}h\d|\d{4})$/', $refLower))
        {
            if ($lower !== $section || $refLower !== $ref)
            {
                return $this->redirectPermanently('/builds/' . $lower . '/' . $refLower . '/');
            }
            // Any tag-shaped string used to render an empty HTTP-200 page.
            // Only real version lines (per the classifier's catalog) exist;
            // when the catalog is unavailable, fail open rather than 404 all.
            $knownTags = \WindowsBuilds\Service\ReleaseClassifier::routableLineTags($lower);
            if ($knownTags && !in_array(strtoupper($refLower), array_map('strtoupper', $knownTags), true))
            {
                throw $this->exception($this->notFound());
            }
            return $this->renderBuildsPage($lower, false, strtoupper($refLower));
        }

        throw $this->exception($this->notFound());
    }

    /**
     * /builds/kb5120998/ -> the newest build a forum title pairs with that KB.
     */
    protected function redirectKbAlias(string $kbNumber)
    {
        $trimmed = ltrim($kbNumber, '0');
        if (!preg_match('/^\d{6,7}$/', $trimmed))
        {
            throw $this->exception($this->notFound());
        }
        $hit = $this->fetchDetailApi('/resolve/kb/' . $trimmed);
        if (!$hit || empty($hit['family']) || empty($hit['build']))
        {
            throw $this->exception($this->notFound());
        }
        return $this->redirectPermanently('/builds/' . $hit['family'] . '/' . $hit['build'] . '/');
    }

    private static ?\GuzzleHttp\ClientInterface $detailHttpClient = null;

    /**
     * Reuse a single Guzzle CurlHandler client per request and attach a
     * persistent libcurl share handle across lsphp requests so TCP keep-alive
     * sockets to the loopback detail API (127.0.0.1:8000) stay warm across
     * php_request_shutdown() boundaries.
     */
    protected static function detailClient(): \GuzzleHttp\ClientInterface
    {
        if (self::$detailHttpClient === null)
        {
            $opts = [
                'handler' => \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\CurlHandler()),
            ];
            if (function_exists('curl_share_init_persistent'))
            {
                $opts['curl'] = [
                    \CURLOPT_SHARE => curl_share_init_persistent([
                        \CURL_LOCK_DATA_CONNECT,
                        \CURL_LOCK_DATA_DNS,
                    ]),
                ];
            }
            self::$detailHttpClient = \XF::app()->http()->createClient($opts);
        }
        return self::$detailHttpClient;
    }

    /** A restarting local API may refuse a connection before any data is sent. */
    private static function requestDetail(string $path): \Psr\Http\Message\ResponseInterface
    {
        $client = self::detailClient();
        $remaining = 8.0;
        $deadline = hrtime(true) + 8_000_000_000;
        $delayUs = 100_000;
        while (true)
        {
            try
            {
                return $client->get(self::DETAIL_API . $path, [
                    'timeout' => $remaining,
                    'connect_timeout' => min(2.0, $remaining),
                    'http_errors' => false,
                    'headers' => ['Accept' => 'application/json'],
                ]);
            }
            catch (\GuzzleHttp\Exception\ConnectException $e)
            {
                // Share the original eight seconds across attempts and sleeps.
                // Never retry HTTP responses, read timeouts or other errors.
                if (($e->getHandlerContext()['errno'] ?? null) !== \CURLE_COULDNT_CONNECT
                    || hrtime(true) + $delayUs * 1000 + 250_000_000 > $deadline)
                {
                    throw $e;
                }
                usleep($delayUs);
                $remaining = ($deadline - hrtime(true)) / 1_000_000_000;
                if ($remaining < 0.05)
                {
                    throw $e;
                }
                $delayUs = min(1_000_000, $delayUs * 2);
            }
        }
    }

    /**
     * GET a JSON document from the detail API. Returns null on 404 and throws a
     * 503 reply on any other failure so the page never renders half-empty.
     */
    protected function fetchDetailApi(string $path): ?array
    {
        // A /build/ bundle carries guest-filtered forum thread titles and URLs. This cache's
        // key has no visibility component and lived 3600 s, so after a security purge the
        // re-render read a hidden or deleted thread's title back (round-4 bug bash,
        // 2026-10-31). FastAPI caches the bundle itself and re-checks the links on every hit.
        $cache = strpos($path, '/build/') === 0 ? null : \XF::app()->cache();
        $cacheKey = 'wf_build_api_' . md5($path . ':' . \WindowsBuilds\Service\ReleaseClassifier::generation());
        if ($cache)
        {
            $cached = $cache->fetch($cacheKey);
            if ($cached === '__not_found__')
            {
                return null;
            }
            if (is_array($cached))
            {
                return $cached;
            }
        }

        try
        {
            $response = self::requestDetail($path);
        }
        catch (\Throwable $e)
        {
            \XF::logError('WindowsBuilds detail API unreachable: ' . $e->getMessage());
            throw $this->exception($this->error('The build tracker is temporarily unavailable. Please try again in a minute.', 503));
        }

        $status = $response->getStatusCode();
        if ($status === 404)
        {
            if ($cache)
            {
                $cache->save($cacheKey, '__not_found__', 300);
            }
            return null;
        }
        $data = json_decode((string) $response->getBody(), true);
        if ($status !== 200 || !is_array($data))
        {
            \XF::logError('WindowsBuilds detail API returned ' . $status . ' for ' . $path);
            throw $this->exception($this->error('The build tracker is temporarily unavailable. Please try again in a minute.', 503));
        }
        if ($cache)
        {
            $cache->save($cacheKey, $data, 3600);
        }
        return $data;
    }

    /**
     * The permalink page for one build number.
     */
    protected function renderBuildPage(string $section, string $build)
    {
        $bundle = $this->fetchDetailApi('/build/' . $section . '/' . $build);
        if (!$bundle)
        {
            throw $this->exception($this->notFound());
        }

        $familyLabel = $bundle['family_label'] ?? 'Windows';
        $tag = $bundle['tag'] ?? null;
        $channel = self::channelLabel($bundle['build_type'] ?? '');
        $line = $tag ? ($familyLabel . ' ' . $tag) : $familyLabel;
        $releaseTs = !empty($bundle['release_date']) ? strtotime($bundle['release_date'] . 'T12:00:00Z') : false;
        $released = $releaseTs !== false ? gmdate('F j, Y', $releaseTs)
            : (!empty($bundle['created']) ? gmdate('F j, Y', (int) $bundle['created']) : null);

        $archList = [];
        $seenArch = [];
        foreach ($bundle['records'] ?? [] as $record)
        {
            $arch = $record['arch'] ?? '';
            if ($arch === '' || isset($seenArch[$arch]))
            {
                continue;
            }
            $seenArch[$arch] = true;
            $archList[] = $record;
        }
        $bundle['downloads'] = $archList;

        // Builds Microsoft lists but the UUP feed never carried (most Server and
        // older Windows 10 releases) have no downloads: say so, don't promise them.
        $fromMicrosoft = ($bundle['source'] ?? 'uup') === 'microsoft';
        if ($fromMicrosoft)
        {
            $description = sprintf(
                '%s build %s%s%s. Microsoft\'s release details, known issues, related builds and every WindowsForum article and thread about it.',
                $line,
                $build,
                ($bundle['kb'] ?? null) ? ' (' . $bundle['kb'] . ')' : '',
                $released ? ', released ' . $released : ''
            );
        }
        else
        {
            $description = sprintf(
                '%s build %s%s%s. Downloads for %s, AI summary, known issues, related builds and every WindowsForum thread about it.',
                $line,
                $build,
                $channel ? ' (' . $channel . ')' : '',
                $released ? ', released ' . $released : '',
                $archList ? implode(' and ', array_map(fn ($r) => $r['arch'], $archList)) : 'all architectures'
            );
        }

        $meta = [
            'title'       => $line . ' build ' . $build . (($bundle['kb'] ?? null) ? ' (' . $bundle['kb'] . ')' : '') . ($fromMicrosoft ? ' — release notes, known issues' : ' — release notes, downloads, known issues'),
            'heading'     => $build,
            'description' => $description,
            'keywords'    => implode(', ', array_filter([$familyLabel . ' ' . $build, $line, $bundle['kb'] ?? null, $familyLabel . ' build ' . $build, $channel ? $familyLabel . ' ' . $channel : null])),
            'canonical'   => 'https://windowsforum.com/builds/' . $section . '/' . $build . '/',
            'line'        => $line,
            'channel'     => $channel,
            'released'    => $released,
            'noindex'     => ($bundle['indexable'] ?? true) === false,
        ];

        // "Ask about this build" posts into Windows Help & Support. Built from
        // the entity so NodeRoutePrefix emits the real prefix (/302/post-thread
        // was a 404, 2026-08-30).
        $askForum = \XF::em()->find(\XF\Entity\Forum::class, self::ASK_FORUM_ID);

        $bundle['summary_html'] = !empty($bundle['summary']) ? self::summaryToHtml((string) $bundle['summary']) : '';

        $view = $this->view('WindowsBuilds:Build', 'windowsbuilds_build', [
            'askForum'  => $askForum,
            'b'         => $bundle,
            'section'   => $section,
            'meta'      => $meta,
            'seoJsonLd' => $this->buildDetailJsonLd($bundle, $meta, $archList),
            'apiBase'   => self::DETAIL_API_PUBLIC,
        ]);
        $view->setPageParams([
            'pageTitle'       => $meta['title'],
            'pageDescription' => $meta['description'],
            // Tells the wf_builds_suppress_default_meta PAGE_CONTAINER modification
            // to skip XF's fallback title/description/site_name/type/share_url
            // macros — the templates emit their own set; leaving both in produced
            // duplicate og:title/og:url and truncated description tags.
            // (Set in both renderBuildPage and renderBuildsPage.)
            'wbBuildsActive'  => true,
        ]);
        return $view;
    }

    /**
     * Public origin of the same API for the page's JS and its JSON links.
     * /api/ on windowsforum.com is XenForo's REST API, so the tracker's
     * endpoints are published on search.windowsforum.com (VITE_API_BASE in
     * /web/windowsbuilds_app/.env.production - keep in step).
     */
    public const DETAIL_API_PUBLIC = 'https://search.windowsforum.com/api/builds';

    /**
     * code | bold | link. Mirrored in the windowsbuilds_build template's inline
     * script and in the tracker app's src/utils/markdown.ts - change all three together.
     */
    protected const SUMMARY_INLINE = '/`([^`\n]+)`|\*\*(?=\S)(.+?)\*\*|\[([^\]\n]{1,200})\]\((https?:\/\/[^\s)]+)\)/s';

    /**
     * Model summaries arrive as plain text with a little inline markdown:
     * **bold**, `code` and [text](https://...) links. Each piece is escaped as
     * it is emitted, so the only markup in the result is what this writes.
     */
    public static function summaryToHtml(string $summary): string
    {
        $paras = preg_split('/\n\s*\n/', trim($summary)) ?: [];
        $out = [];
        foreach ($paras as $para)
        {
            $html = trim(self::summaryInlineToHtml(trim($para)));
            if ($html !== '')
            {
                $out[] = '<p>' . nl2br($html) . '</p>';
            }
        }
        return implode('', $out);
    }

    protected static function summaryInlineToHtml(string $text): string
    {
        $flags = PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL;
        if (!preg_match_all(self::SUMMARY_INLINE, $text, $matches, $flags))
        {
            return self::summaryTextToHtml($text);
        }
        $out = '';
        $pos = 0;
        foreach ($matches as $m)
        {
            $out .= self::summaryTextToHtml(substr($text, $pos, $m[0][1] - $pos));
            if ($m[1][0] !== null)
            {
                $out .= '<code>' . self::summaryEscape($m[1][0]) . '</code>';
            }
            else if ($m[2][0] !== null)
            {
                $out .= '<strong>' . self::summaryInlineToHtml($m[2][0]) . '</strong>';
            }
            else
            {
                // "utm_source=openai" is the model's own tag on every link it cites.
                $url = preg_replace_callback(
                    '/([?&])utm_source=openai(?:&|(?=#)|$)/',
                    fn ($u) => str_ends_with($u[0], '&') ? $u[1] : '',
                    $m[4][0]
                );
                $out .= '<a href="' . self::summaryEscape($url) . '" rel="nofollow noopener" target="_blank">'
                    . self::summaryEscape(str_replace(['**', '`'], '', $m[3][0])) . '</a>';
            }
            $pos = $m[0][1] + strlen($m[0][0]);
        }
        return $out . self::summaryTextToHtml(substr($text, $pos));
    }

    /** Text between the inline pieces: no bare "(https://...)" leftovers, no unpaired markers. */
    protected static function summaryTextToHtml(string $text): string
    {
        $text = preg_replace('/\s*\(https?:\/\/[^\s)]*\)/', '', $text) ?? $text;
        return self::summaryEscape(str_replace(['**', '`'], '', $text));
    }

    protected static function summaryEscape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function channelLabel(string $buildType): string
    {
        $map = [
            'release'         => 'Release',
            'release-preview' => 'Release Preview',
            'beta'            => 'Beta',
            'dev'             => 'Dev',
            'canary'          => 'Canary',
            'experimental'    => 'Experimental',
            'insider'         => 'Insider',
        ];
        return $map[$buildType] ?? ucfirst($buildType);
    }

    protected function buildDetailJsonLd(array $bundle, array $meta, array $archList): string
    {
        $software = [
            '@type'               => 'SoftwareApplication',
            'name'                => $meta['line'] . ' build ' . $bundle['build'],
            'softwareVersion'     => $bundle['build'],
            'applicationCategory' => 'OperatingSystem',
            'operatingSystem'     => $bundle['family_label'] ?? 'Windows',
            'url'                 => $meta['canonical'],
            'publisher'           => ['@type' => 'Organization', 'name' => 'Microsoft'],
            'offers'              => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
        ];
        if (!empty($bundle['created_iso']))
        {
            $software['datePublished'] = $bundle['release_date'] ?? $bundle['created_iso'];
        }
        if ($archList)
        {
            $software['processorRequirements'] = implode(', ', array_map(fn ($r) => $r['arch'], $archList));
            if (!empty($archList[0]['download_url']))
            {
                $software['downloadUrl'] = $archList[0]['download_url'];
            }
        }
        if (!empty($bundle['summary']))
        {
            $software['description'] = mb_substr(strip_tags((string) $bundle['summary']), 0, 300);
        }

        $crumbs = [
            ['Builds', 'https://windowsforum.com/builds/'],
            [$bundle['family_label'] ?? 'Windows', 'https://windowsforum.com' . ($bundle['index_url'] ?? '/builds/')],
        ];
        if (!empty($bundle['tag']) && !empty($bundle['tag_url']))
        {
            $crumbs[] = [$bundle['tag'], 'https://windowsforum.com' . $bundle['tag_url']];
        }
        $crumbs[] = [$bundle['build'], $meta['canonical']];
        $crumbItems = [];
        foreach ($crumbs as $i => [$name, $url])
        {
            $crumbItems[] = ['@type' => 'ListItem', 'position' => $i + 1, 'name' => $name, 'item' => $url];
        }

        $data = [
            '@context' => 'https://schema.org',
            '@graph'   => [
                $software,
                ['@type' => 'BreadcrumbList', 'itemListElement' => $crumbItems],
            ],
        ];
        // See buildSeoJsonLd(): HEX flags keep feed text from closing the script block.
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    protected function renderBuildsPage($section = 'windows11', $isBareLanding = false, ?string $tag = null)
    {
        // Get React asset files. NOTE: the three array entries below are rewritten
        // by /web/windowsbuilds_app/update-controller.sh via sed after every SPA
        // deploy: keep each as KEY => PATH in single quotes on its own line. This
        // comment must not spell an entry out, or the scripts that read the
        // active paths (first match wins) and check the rewrite would match it.
        $assets = [
            'css' => '/js/WindowsBuilds/index-CDkZA9b3.css',
            'js' => '/js/WindowsBuilds/index-Cy7pUGSN.js',
            'vendor' => '/js/WindowsBuilds/vendor-vVBNBLL0.js',
        ];

        $meta = $this->getSectionMeta($section, $isBareLanding);
        $topBuilds = $this->getTopBuildsForSection($section, $tag ? 60 : 25, $tag);
        if ($tag !== null)
        {
            $meta = $this->applyTagMeta($meta, $section, $tag);
        }
        $seoJsonLd = $this->buildSeoJsonLd($meta, $topBuilds);

        $view = $this->view('WindowsBuilds:Builds', 'windowsbuilds_builds', [
            'reactAssets' => $assets,
            'section'     => $section,
            'tag'         => $tag,
            'meta'        => $meta,
            'topBuilds'   => $topBuilds,
            'versionLines' => \WindowsBuilds\Service\ReleaseClassifier::lineTags((string) $section),
            'seoJsonLd'   => $seoJsonLd,
        ]);
        $view->setPageParams([
            'pageTitle'       => $meta['title'],
            'pageDescription' => $meta['description'],
            // See renderBuildPage: suppresses XF's fallback metadata
            // macros via wf_builds_suppress_default_meta.
            'wbBuildsActive'  => true,
        ]);
        return $view;
    }

    /**
     * /builds/<family>/<tag>/ — one version line of a family.
     */
    protected function applyTagMeta(array $meta, string $section, string $tag): array
    {
        $family = ['windows11' => 'Windows 11', 'windows10' => 'Windows 10', 'windowsserver' => 'Windows Server'][$section] ?? 'Windows';
        $line = $section === 'windowsserver' && preg_match('/^\d{4}$/', $tag) ? $family . ' ' . $tag : $family . ' ' . $tag;
        $meta['title'] = $line . ' builds — every release, with permalinks';
        $meta['heading'] = $line . ' builds';
        $meta['description'] = 'Every ' . $line . ' build in order, newest first: retail cumulative updates, Release Preview and Insider flights, each with its own permanent page, downloads and forum coverage.';
        $meta['keywords'] = $line . ' builds, ' . $line . ' build numbers, ' . $line . ' cumulative update, ' . $line . ' latest build';
        $meta['canonical'] = 'https://windowsforum.com/builds/' . $section . '/' . strtolower($tag) . '/';
        return $meta;
    }

    /**
     * Per-section SEO metadata. Strings mirror those in
     * /web/windowsbuilds_app/src/App.tsx so server and client agree.
     */
    protected function getSectionMeta($section, $isBareLanding = false)
    {
        $base = 'https://windowsforum.com/builds';

        if ($isBareLanding) {
            return [
                'title'       => 'Windows, Edge & Office Builds Tracker - All Microsoft Updates',
                'heading'     => 'Microsoft Builds Tracker',
                'description' => 'Track the latest Windows 11, Windows 10, Windows Server, Microsoft Edge, and Office 365 builds across all channels. Real-time updates, version history, download links, and AI-generated summaries.',
                'keywords'    => 'Windows builds, Microsoft builds tracker, Windows updates, Edge builds, Office 365 updates, Windows 11, Windows 10',
                'canonical'   => $base . '/',
            ];
        }

        $map = [
            'windows11' => [
                'title'       => 'Windows 11 Builds Tracker - Public & Insider Releases',
                'heading'     => 'Windows 11 Builds',
                'description' => 'Track Windows 11 public releases and Insider flights across Experimental, Beta and Release Preview. Version history, support dates, download links, and AI summaries.',
                'keywords'    => 'Windows 11 builds, Windows 11 27H2, Windows 11 26H2, Windows 11 25H2, Windows 11 24H2, Windows 11 Experimental, Windows 11 Release Preview, Windows 11 Insider, Windows 11 Canary, Windows 11 enablement package',
                'canonical'   => $base . '/windows11/',
            ],
            'windows10' => [
                'title'       => 'Windows 10 Builds Tracker - 22H2 & End of Support',
                'heading'     => 'Windows 10 Builds',
                'description' => 'Regular Windows 10 support ended October 14, 2025. Track the Windows 10 22H2 servicing history and Extended Security Updates (ESU).',
                'keywords'    => 'Windows 10 builds, Windows 10 22H2, Windows 10 end of support, Windows 10 ESU, Windows 10 19045, Windows 10 EOL',
                'canonical'   => $base . '/windows10/',
            ],
            'windowsserver' => [
                'title'       => 'Windows Server Builds - Server 2025, 2022 & LTSC',
                'heading'     => 'Windows Server Builds',
                'description' => 'Track Windows Server builds across LTSC and the Annual Channel, including Windows Server 2025 (26100) and Server 2022. Monitor cumulative updates, hotpatch baselines, and Insider previews.',
                'keywords'    => 'Windows Server builds, Windows Server 2025, Windows Server 2022, Server LTSC, Server Annual Channel, Server hotpatch, Server Insider',
                'canonical'   => $base . '/windowsserver/',
            ],
            'edge' => [
                'title'       => 'Microsoft Edge Builds - Stable, Beta, Dev & Canary Versions',
                'heading'     => 'Microsoft Edge Builds',
                'description' => 'Track Microsoft Edge browser builds across all channels. Monitor Stable, Beta, Dev, and Canary releases with download links for all platforms.',
                'keywords'    => 'Microsoft Edge builds, Edge browser versions, Edge Canary, Edge Dev, Edge Beta, Edge stable, Edge downloads',
                'canonical'   => $base . '/edge/',
            ],
            'office365' => [
                'title'       => 'Office 365 & Microsoft 365 Builds - Updates Tracker',
                'heading'     => 'Office 365 Builds',
                'description' => 'Monitor Office 365 and Microsoft 365 builds. Track updates for Current Channel, Monthly Enterprise, Semi-Annual channels with version history.',
                'keywords'    => 'Office 365 builds, Microsoft 365 updates, Office updates, Office version history, Office Current Channel',
                'canonical'   => $base . '/office365/',
            ],
        ];

        return $map[$section] ?? $map['windows11'];
    }

    /**
     * Fetch the latest builds for a section, normalized for the server-rendered
     * list and the JSON-LD ItemList. Returns [] on any backend failure so the
     * page never blocks on upstream.
     */
    protected function getTopBuildsForSection($section, $limit = 25, ?string $tag = null)
    {
        try {
            switch ($section) {
                case 'windows11':
                case 'windows10':
                case 'windowsserver':
                    $label = $section === 'windows11' ? 'Windows 11'
                        : ($section === 'windows10' ? 'Windows 10' : 'Windows Server');
                    // A version line lists its whole history, not the last 30 days.
                    $data = $tag
                        ? \WindowsBuilds\Widget\LatestBuilds::fetchBuilds($label, 'amd64', 'All', 'All', false)
                        : \WindowsBuilds\Widget\LatestBuilds::fetchBuilds($label, 'amd64', 'Last 30 Days', date('Y'), true);
                    break;
                case 'edge':
                    $data = \WindowsBuilds\Widget\LatestBuilds::fetchEdgeBuilds('Last 30 Days', date('Y'), 'amd64', true);
                    break;
                case 'office365':
                    $data = \WindowsBuilds\Widget\LatestBuilds::fetchOfficeBuilds('Last 30 Days', date('Y'), '', '', true);
                    break;
                default:
                    return [];
            }
        } catch (\Throwable $e) {
            \XF::logError('WindowsBuilds SSR top-builds fetch failed: ' . $e->getMessage());
            return [];
        }

        $builds = array_values($data['builds'] ?? []);

        $isWindows = in_array($section, self::WINDOWS_SECTIONS, true);
        $tagNeedle = $tag !== null ? strtolower($tag) : null;
        $normalized = [];
        $seenBuild = [];
        foreach ($builds as $build) {
            $number = (string) ($build['build_number'] ?? $build['build'] ?? '');
            if ($tagNeedle !== null) {
                $title = strtolower((string) ($build['title'] ?? ''));
                $matches = strpos($title, $tagNeedle) !== false
                    || ($section === 'windowsserver' && strpos($title, 'server ' . $tagNeedle) !== false)
                    || (self::tagForBase($section, $number) === strtoupper($tagNeedle));
                if (!$matches) {
                    continue;
                }
                if ($number !== '' && isset($seenBuild[$number])) {
                    continue; // one row per build number on a version-line page
                }
                $seenBuild[$number] = true;
            }
            $ts = $build['created_timestamp'] ?? null;
            if (!$ts && isset($build['created']) && is_numeric($build['created'])) {
                $ts = (int) $build['created'];
            }
            if (!$ts && !empty($build['releaseDate'])) {
                $parsed = strtotime($build['releaseDate']);
                if ($parsed !== false) {
                    $ts = $parsed;
                }
            }
            if (!$ts) {
                // A build with no usable date is still listed; it just sorts last.
                $ts = 0;
            }
            if ($number === '') {
                $number = (string) ($build['version'] ?? '');
            }
            $permalink = ($isWindows && preg_match('/^\d{4,5}\.\d{1,6}$/', $number))
                ? '/builds/' . $section . '/' . $number . '/'
                : '';
            $normalized[] = [
                'name'      => $build['title'] ?? '',
                'version'   => $number,
                'ts'        => (int) $ts,
                'url'       => $this->buildLinkForBuild($build),
                'permalink' => $permalink,
                'release_date' => $build['release_date'] ?? null,
            ];
        }

        // By the date the row shows; the listing time only breaks ties.
        usort($normalized, function ($a, $b) {
            $day = fn(array $row): string => $row['release_date'] ?: gmdate('Y-m-d', $row['ts']);
            return [$day($b), $b['ts']] <=> [$day($a), $a['ts']];
        });
        $normalized = array_slice($normalized, 0, $limit);

        $items = [];
        foreach ($normalized as $row) {
            $items[] = [
                'name'          => $row['name'],
                'version'       => $row['version'],
                'datePublished' => $row['release_date'] ?: ($row['ts'] ? gmdate('c', $row['ts']) : ''),
                'url'           => $row['url'],
                'permalink'     => $row['permalink'],
            ];
        }
        return $items;
    }

    /**
     * Version line of a build from its UUP title (NNHN tag, or "Server 2025"),
     * falling back to the base map. Shared with /wf-builds.php.
     */
    public static function tagForTitle(string $section, string $title, string $build): ?string
    {
        return \WindowsBuilds\Service\ReleaseClassifier::versionTag($section, $title, $build);
    }

    public static function tagForBase(string $section, string $build): ?string
    {
        return \WindowsBuilds\Service\ReleaseClassifier::versionTag($section, '', $build);
    }

    /**
     * Best available outbound link for a normalized build: UUP Dump's per-UUID
     * download page for Windows, the first artifact for Edge. Office builds have
     * no per-build installer link, so they render unlinked.
     */
    protected function buildLinkForBuild(array $build): string
    {
        $title = (string) ($build['title'] ?? '');
        $isDotnet = ($build['kind'] ?? null) === 'dotnet' || stripos($title, '.net') !== false;
        $isSetup = (bool) preg_match('/\bOOBE\b|setup dynamic|safe ?os/i', $title);
        if ($isDotnet && preg_match('/\b(KB\d{6,8})\b/i', $title, $m)) {
            return 'https://www.catalog.update.microsoft.com/Search.aspx?q=' . strtoupper($m[1]);
        }
        if (!empty($build['uuid']) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i', (string) $build['uuid'])) {
            $page = ($isDotnet || $isSetup) ? 'findfiles.php' : 'selectlang.php';
            return 'https://uupdump.net/' . $page . '?id=' . urlencode((string) $build['uuid']);
        }
        foreach ((array) ($build['artifacts'] ?? []) as $artifact) {
            $url = $artifact['url'] ?? '';
            if (is_string($url) && preg_match('#^https://#i', $url)) {
                return $url;
            }
        }
        return '';
    }

    /**
     * Build a WebApplication + ItemList JSON-LD blob as an encoded string.
     * Template emits it via {$seoJsonLd|raw} inside a <script> tag.
     */
    protected function buildSeoJsonLd(array $meta, array $topBuilds)
    {
        $itemListElements = [];
        foreach ($topBuilds as $i => $item) {
            if (empty($item['name'])) {
                continue;
            }
            $entry = [
                '@type'    => 'ListItem',
                'position' => $i + 1,
                'name'     => $item['name'],
            ];
            if (!empty($item['version'])) {
                $software = [
                    '@type'         => 'SoftwareApplication',
                    'name'          => $item['name'],
                    'softwareVersion' => $item['version'],
                    'applicationCategory' => 'OperatingSystem',
                ];
                // Linking list items to a real page (UUP dump / artifact URL)
                // lets crawlers treat them as destinations rather than labels.
                $target = !empty($item['permalink']) ? 'https://windowsforum.com' . $item['permalink'] : ($item['url'] ?? '');
                if (!empty($target)) {
                    $entry['url'] = $target;
                    $software['url'] = $target;
                }
                if (!empty($item['datePublished'])) {
                    $software['datePublished'] = $item['datePublished'];
                }
                $entry['item'] = $software;
            }
            $itemListElements[] = $entry;
        }

        $data = [
            '@context'            => 'https://schema.org',
            '@type'               => 'WebApplication',
            'name'                => $meta['title'],
            'description'         => $meta['description'],
            'url'                 => $meta['canonical'],
            'applicationCategory' => 'UtilitiesApplication',
            'operatingSystem'     => 'Web Browser',
            'offers'              => [
                '@type'         => 'Offer',
                'price'         => '0',
                'priceCurrency' => 'USD',
            ],
            'publisher' => [
                '@type' => 'Organization',
                'name'  => 'WindowsForum',
                'url'   => 'https://windowsforum.com',
            ],
        ];

        if ($itemListElements) {
            $data['mainEntity'] = [
                '@type'           => 'ItemList',
                'name'            => $meta['heading'],
                'numberOfItems'   => count($itemListElements),
                'itemListElement' => $itemListElements,
            ];
        }

        // Emitted raw into <script type="application/ld+json"> via {$seoJsonLd|raw}.
        // Feed-sourced name/version can contain "</script>"; JSON_HEX_TAG (and the
        // companion flags) escape < > & ' " so a feed value can't break out of the
        // script block. Do NOT re-add JSON_UNESCAPED_SLASHES — it un-escapes the "/"
        // in "</script>" and reopens the XSS.
        return json_encode(
            $data,
            JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );
    }
}
