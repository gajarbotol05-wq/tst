<?php
/**
 * MovieLinkBD Scraper - Final Fixed api/index.php
 * 
 * ফিচার:
 * ১. CORS + OPTIONS হ্যান্ডলিং
 * ২. mlbdInlinePlayerData ডিকোড (Base64 + LCG XOR)
 * ৩. window.__PD2 JSON পার্সিং (নতুন প্লেয়ার ফরম্যাট)
 * ৪. iframe#mlbdHdFrame ফলো করে ভেতরের পেজ থেকে ডেটা আনা
 * ৫. episodes[] ও sources[] নরমালাইজেশন
 * ৬. ভিডিও প্রক্সি (?proxy=) - নিজের সার্ভার দিয়ে স্ট্রিম
 */

ob_start();

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=utf-8');

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

$baseUrl = 'https://3yus3s.movielinkbd.cx';
$timeout = 20;

// ============================================================
// ১. URL নরমালাইজেশন
// ============================================================
function toAbsoluteUrl(?string $url, string $baseUrl): ?string
{
    if ($url === null) return null;
    $url = trim($url);
    if ($url === '') return null;
    if (stripos($url, 'data:image/svg+xml') === 0) return null;
    if (stripos($url, 'javascript:') === 0) return null;
    if (strpos($url, '//') === 0) return 'https:' . $url;
    if (preg_match('#^https?://#i', $url)) return $url;
    if (stripos($url, 'data:') === 0) return $url;
    return rtrim($baseUrl, '/') . '/' . ltrim($url, '/');
}

// ============================================================
// ২. cURL ফেচ
// ============================================================
function fetchHtml(string $url, int $timeout = 20): ?string
{
    if (!function_exists('curl_init')) return null;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9,bn;q=0.8',
            'Referer: ' . $url,
        ],
    ]);
    $html     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($html === false || $httpCode < 200 || $httpCode >= 400) return null;
    return $html;
}

// ============================================================
// ৩. mlbdInlinePlayerData ডিকোড (Base64 + LCG XOR)
// ============================================================
function decodeInlinePlayerData(string $html): ?array
{
    $pattern = '/<script[^>]*id=["\']mlbdInlinePlayerData["\'][^>]*>(.*?)<\/script>/is';
    if (!preg_match($pattern, $html, $m)) return null;

    $fullTag    = $m[0];
    $base64Body = trim($m[1]);
    if ($base64Body === '') return null;

    $seed = 0; $rounds = 0;
    if (preg_match('/data-s=["\']([0-9a-fA-F]+)["\']/', $fullTag, $sm)) {
        $seed = intval(preg_replace('/^0x/i', '', $sm[1]), 16) & 0xFFFFFFFF;
    }
    if (preg_match('/data-r=["\'](\d+)["\']/', $fullTag, $rm)) {
        $rounds = (int)$rm[1];
    }

    $raw = base64_decode($base64Body, true);
    if ($raw === false) return null;

    $state = $seed; $mask = 0xFFFFFFFF;
    for ($i = 0; $i < $rounds; $i++) $state = (($state * 1103515245) + 12345) & $mask;

    $out = '';
    $len = strlen($raw);
    for ($i = 0; $i < $len; $i++) {
        $state = (($state * 1103515245) + 12345) & $mask;
        $key   = ($state >> 16) & 0xFF;
        $out  .= chr(ord($raw[$i]) ^ $key);
    }
    $data = json_decode($out, true);
    return (json_last_error() === JSON_ERROR_NONE && is_array($data)) ? $data : null;
}

// ============================================================
// ৪. window.__PD2 JSON পার্সিং
// ============================================================
function extractPD2Data(string $html): ?array
{
    // প্যাটার্ন ১: window.__PD2 = {...};
    if (preg_match('/window\.__PD2\s*=\s*(\{.*?\});/s', $html, $m)) {
        $data = json_decode($m[1], true);
        if (is_array($data)) return $data;
    }
    // প্যাটার্ন ২: var/let/const __PD2 = {...};
    if (preg_match('/(?:var|let|const)\s+__PD2\s*=\s*(\{.*?\});/s', $html, $m)) {
        $data = json_decode($m[1], true);
        if (is_array($data)) return $data;
    }
    // প্যাটার্ন ৩: __PD2["key"] = ... (অবজেক্ট অ্যাসাইনমেন্ট)
    if (preg_match('/__PD2\s*=\s*(\{.*?\})/s', $html, $m)) {
        $data = json_decode($m[1], true);
        if (is_array($data)) return $data;
    }
    return null;
}

// ============================================================
// ৫. iframe#mlbdHdFrame থেকে ভেতরের পেজের URL বের করা
// ============================================================
function extractHdFrameUrl(string $html, string $baseUrl): ?string
{
    if (preg_match('/<iframe[^>]*id=["\']mlbdHdFrame["\'][^>]*src=["\']([^"\']+)["\']/i', $html, $m)) {
        return toAbsoluteUrl($m[1], $baseUrl);
    }
    if (preg_match('/<iframe[^>]*src=["\']([^"\']*\/p\/[^"\']+)["\'][^>]*id=["\']mlbdHdFrame["\']/i', $html, $m)) {
        return toAbsoluteUrl($m[1], $baseUrl);
    }
    return null;
}

// ============================================================
// ৬. ভিডিওর ধরন
// ============================================================
function detectVideoType(string $url): string
{
    $u = strtolower($url);
    if (strpos($u, '.m3u8') !== false) return 'hls';
    if (preg_match('/\.(mp4|mkv|webm)(\?|$)/', $u)) return 'direct';
    if (strpos($u, 'youtube.com') !== false || strpos($u, 'youtu.be') !== false) return 'youtube';
    return 'embed';
}

// ============================================================
// ৭. episodes[] ও sources[] নরমালাইজেশন
// ============================================================
function normalizeEpisodes(?array $inline, string $baseUrl): array
{
    $episodes = [];
    if (!$inline) return $episodes;

    // বিভিন্ন সম্ভাব্য কী
    $rawEpisodes = $inline['episodes'] ?? $inline['ep'] ?? $inline['items'] ?? null;

    if (is_array($rawEpisodes) && count($rawEpisodes) > 0) {
        if (array_keys($rawEpisodes) !== range(0, count($rawEpisodes) - 1)) {
            $rawEpisodes = array_values($rawEpisodes);
        }
        foreach ($rawEpisodes as $i => $ep) {
            if (!is_array($ep)) continue;
            $epTitle = $ep['label'] ?? $ep['title'] ?? $ep['name'] ?? ('এপিসোড ' . ($i + 1));
            $sources = [];
            $rawSources = $ep['sources'] ?? $ep['servers'] ?? $ep['links'] ?? [];
            if (is_array($rawSources)) {
                foreach ($rawSources as $sIdx => $src) {
                    if (is_string($src)) {
                        $url = toAbsoluteUrl($src, $baseUrl);
                        if ($url) $sources[] = ['label' => 'Source ' . ($sIdx + 1), 'url' => $url, 'type' => detectVideoType($url)];
                    } elseif (is_array($src)) {
                        $url = $src['url'] ?? $src['file'] ?? $src['link'] ?? $src['src'] ?? '';
                        $url = toAbsoluteUrl($url, $baseUrl);
                        if ($url) {
                            $sources[] = [
                                'label' => $src['quality'] ?? $src['label'] ?? $src['name'] ?? ('Source ' . ($sIdx + 1)),
                                'url'   => $url,
                                'type'  => detectVideoType($url),
                            ];
                        }
                        $dl = $src['download_url'] ?? '';
                        $dl = toAbsoluteUrl($dl, $baseUrl);
                        if ($dl && $dl !== $url) {
                            $sources[] = [
                                'label' => ($src['quality'] ?? $src['label'] ?? 'Download') . ' (Download)',
                                'url'   => $dl,
                                'type'  => detectVideoType($dl),
                            ];
                        }
                    }
                }
            }
            $episodes[] = ['title' => trim((string)$epTitle), 'sources' => $sources];
        }
    }

    // সরাসরি sources[] থাকলে
    if (empty($episodes) && isset($inline['sources']) && is_array($inline['sources'])) {
        $sources = [];
        foreach ($inline['sources'] as $sIdx => $src) {
            if (is_string($src)) {
                $url = toAbsoluteUrl($src, $baseUrl);
                if ($url) $sources[] = ['label' => 'Source ' . ($sIdx + 1), 'url' => $url, 'type' => detectVideoType($url)];
            } elseif (is_array($src)) {
                $url = $src['url'] ?? $src['file'] ?? $src['link'] ?? '';
                $url = toAbsoluteUrl($url, $baseUrl);
                if ($url) {
                    $sources[] = [
                        'label' => $src['quality'] ?? $src['label'] ?? $src['name'] ?? ('Source ' . ($sIdx + 1)),
                        'url'   => $url,
                        'type'  => detectVideoType($url),
                    ];
                }
            }
        }
        if (!empty($sources)) {
            $episodes[] = ['title' => $inline['title'] ?? 'Full Movie', 'sources' => $sources];
        }
    }
    return $episodes;
}

// ============================================================
// ৮. ভিডিও প্রক্সি
// ============================================================
function proxyVideo(string $url, string $referer): void
{
    $host = parse_url($url, PHP_URL_HOST);
    $allowedHosts = ['movielinkbd', 'dramalinkbd', 'fsldownload', 'movielinkapp'];
    $ok = false;
    foreach ($allowedHosts as $h) {
        if ($host && stripos($host, $h) !== false) { $ok = true; break; }
    }
    if (!$ok) { http_response_code(403); exit('Forbidden host'); }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 0,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        CURLOPT_HTTPHEADER     => [
            'Referer: ' . $referer,
            'Origin: ' . $referer,
            'Accept: */*',
            'Range: ' . ($_SERVER['HTTP_RANGE'] ?? 'bytes=0-'),
        ],
    ]);
    curl_exec($ch);
    curl_close($ch);
    exit;
}

// ============================================================
// ৯. মূল কার্যক্রম
// ============================================================
try {
    // ভিডিও প্রক্সি
    if (isset($_GET['proxy'])) {
        $proxyUrl = base64_decode($_GET['proxy'], true);
        if (!$proxyUrl) { http_response_code(400); exit('Invalid proxy'); }
        $referer = $_GET['referer'] ?? $baseUrl . '/';
        header_remove('Content-Type');
        proxyVideo($proxyUrl, $referer);
    }

    $requestedPath = isset($_GET['url']) ? trim((string)$_GET['url']) : '';
    $isDetail      = $requestedPath !== '';

    if ($isDetail) {
        $targetUrl = toAbsoluteUrl($requestedPath, $baseUrl);
        $host = parse_url($targetUrl, PHP_URL_HOST);
        if (!$host || stripos($host, 'movielinkbd') === false) {
            throw new Exception('অনুমোদিত ডোমেইন নয়');
        }
    } else {
        $targetUrl = rtrim($baseUrl, '/') . '/';
    }

    $html = fetchHtml($targetUrl, $timeout);
    if ($html === null) {
        if (ob_get_level() > 0) ob_end_clean();
        http_response_code(502);
        echo json_encode(['success' => false, 'error' => 'টার্গেট সাইট থেকে ডেটা আনা যায়নি।'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ---- ডিকোডিং চেষ্টা: প্রথমে mlbdInlinePlayerData, তারপর window.__PD2 ----
    $inlineData = decodeInlinePlayerData($html);
    if ($inlineData === null) {
        $inlineData = extractPD2Data($html);
    }

    // ---- যদি এখনো না পাওয়া যায়, iframe#mlbdHdFrame ফলো করা ----
    if ($inlineData === null) {
        $hdFrameUrl = extractHdFrameUrl($html, $baseUrl);
        if ($hdFrameUrl) {
            $frameHtml = fetchHtml($hdFrameUrl, $timeout);
            if ($frameHtml !== null) {
                $inlineData = decodeInlinePlayerData($frameHtml);
                if ($inlineData === null) {
                    $inlineData = extractPD2Data($frameHtml);
                }
            }
        }
    }

    // ---- ডিটেইল মোড ----
    if ($isDetail) {
        $meta = extractDetailMeta($html, $inlineData, $baseUrl);
        $episodes = normalizeEpisodes($inlineData, $baseUrl);

        $proxyBase = (isset($_SERVER['HTTPS']) ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'] . $_SERVER['PHP_SELF'];
        foreach ($episodes as &$ep) {
            foreach ($ep['sources'] as &$src) {
                $encoded = base64_encode($src['url']);
                $src['proxy_url'] = $proxyBase . '?proxy=' . urlencode($encoded) . '&referer=' . urlencode($targetUrl);
            }
        }
        unset($ep, $src);

        $videoLinks = [];
        foreach ($episodes as $ep) {
            foreach ($ep['sources'] as $src) {
                $videoLinks[] = $src['proxy_url'];
            }
        }

        $output = [
            'success'     => true,
            'mode'        => 'detail',
            'source_url'  => $targetUrl,
            'scraped_at'  => date('c'),
            'title'       => $meta['title'] ?: 'শিরোনাম নেই',
            'poster'      => $meta['poster'],
            'banner'      => $meta['banner'] ?: $meta['poster'],
            'description' => $meta['description'],
            'episodes'    => $episodes,
            'video_links' => array_values(array_unique($videoLinks)),
            'debug'       => [
                'inline_decoded' => $inlineData !== null,
                'pd2_found'      => extractPD2Data($html) !== null,
                'hd_frame_followed' => isset($hdFrameUrl) && $hdFrameUrl !== null,
            ],
        ];
    } else {
        // ---- ক্যাটালগ মোড (হোমপেজ) ----
        $movieCards = extractMovieCards($html, $baseUrl);
        $output = [
            'success'     => true,
            'mode'        => 'catalog',
            'source_url'  => $targetUrl,
            'scraped_at'  => date('c'),
            'total_cards' => count($movieCards),
            'movie_cards' => $movieCards,
        ];
    }

    if (ob_get_level() > 0) ob_end_clean();
    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;

} catch (Throwable $e) {
    if (ob_get_level() > 0) ob_end_clean();
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Server error: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
    exit;
}

// ============================================================
// ১০. সহায়ক: মেটা এক্সট্রাকশন
// ============================================================
function extractDetailMeta(string $html, ?array $inline, string $baseUrl): array
{
    $meta = ['title' => $inline['title'] ?? null, 'poster' => null, 'banner' => null, 'description' => null];
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xpath = new DOMXPath($dom);

    $ogImage = $xpath->query("//meta[@property='og:image']/@content");
    if ($ogImage && $ogImage->length > 0) {
        $meta['banner'] = toAbsoluteUrl($ogImage->item(0)->nodeValue, $baseUrl);
    }
    if ($inline) {
        $p = $inline['poster'] ?? $inline['image'] ?? null;
        if ($p) $meta['poster'] = toAbsoluteUrl($p, $baseUrl);
        if (!empty($inline['description'])) $meta['description'] = $inline['description'];
    }
    if (!$meta['poster'] && $meta['banner']) $meta['poster'] = $meta['banner'];
    if (!$meta['title']) {
        $h1 = $xpath->query("//h1");
        if ($h1 && $h1->length > 0) $meta['title'] = trim($h1->item(0)->textContent);
    }
    if (!$meta['description']) {
        $desc = $xpath->query("//meta[@name='description']/@content");
        if ($desc && $desc->length > 0) $meta['description'] = trim($desc->item(0)->nodeValue);
    }
    return $meta;
}

function extractMovieCards(string $html, string $baseUrl): array
{
    $cards = [];
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xpath = new DOMXPath($dom);
    $seen = [];
    $links = $xpath->query("//a[contains(@href, '/movie/') or contains(@href, '/series/') or contains(@href, '/anime/') or contains(@href, '/drama/')]");
    if ($links) {
        foreach ($links as $a) {
            $href = trim($a->getAttribute('href'));
            if ($href === '') continue;
            $fullLink = toAbsoluteUrl($href, $baseUrl);
            if (!$fullLink || isset($seen[$fullLink])) continue;

            $poster = null;
            $imgs = $xpath->query(".//img", $a);
            if ($imgs && $imgs->length > 0) {
                $img = $imgs->item(0);
                $src = $img->getAttribute('data-src') ?: $img->getAttribute('src');
                if ($src && stripos($src, 'data:image/svg+xml') !== 0) {
                    $poster = toAbsoluteUrl($src, $baseUrl);
                }
            }
            $title = trim($a->getAttribute('title'));
            if ($title === '' && $imgs && $imgs->length > 0) $title = trim($imgs->item(0)->getAttribute('alt'));
            if ($title === '') $title = trim(preg_replace('/\s+/', ' ', $a->textContent));
            if (!$poster && $title === '') continue;

            $seen[$fullLink] = true;
            $cat = 'movie';
            if (stripos($href, '/series/') !== false) $cat = 'series';
            elseif (stripos($href, '/anime/') !== false) $cat = 'anime';
            elseif (stripos($href, '/drama/') !== false) $cat = 'drama';

            $cards[] = [
                'title'    => $title !== '' ? $title : 'শিরোনাম নেই',
                'poster'   => $poster,
                'link'     => $fullLink,
                'path'     => parse_url($fullLink, PHP_URL_PATH) ?: $href,
                'category' => $cat,
            ];
        }
    }
    return $cards;
}
