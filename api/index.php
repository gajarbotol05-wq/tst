<?php
/**
 * MovieLinkBD Scraper - Final Complete api/index.php
 * 
 * ফিচার:
 * ১. CORS + OPTIONS হ্যান্ডলিং
 * ২. ob_start() দিয়ে পরিষ্কার JSON আউটপুট
 * ৩. mlbdInlinePlayerData ডিকোড (Base64 + LCG XOR)
 * ৪. সব আপেক্ষিক লিংক -> পূর্ণ URL
 * ৫. আসল পোস্টার/ব্যানার এক্সট্রাকশন
 * ৬. ডুপ্লিকেট কার্ড বাদ
 * ৭. episodes[] ও sources[] নরমালাইজেশন
 * ৮. data-dl ডাউনলোড লিংক ডিকোড (ফলব্যাক)
 */

// ============================================================
// ১. বাফারিং ও হেডার
// ============================================================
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

// ============================================================
// ২. কনফিগারেশন
// ============================================================
$baseUrl = 'https://3yus3s.movielinkbd.cx';
$timeout = 25;

// ============================================================
// ৩. সহায়ক ফাংশন: URL নরমালাইজেশন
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
// ৪. cURL ফেচ (ব্রাউজার-সদৃশ হেডার)
// ============================================================
function fetchHtml(string $url, int $timeout = 25): ?string
{
    if (!function_exists('curl_init')) return null;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_ENCODING       => '',
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9,bn;q=0.8',
            'Cache-Control: no-cache',
            'Sec-Fetch-Dest: document',
            'Sec-Fetch-Mode: navigate',
            'Sec-Fetch-Site: none',
            'Upgrade-Insecure-Requests: 1',
        ],
    ]);

    $html     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($html === false || $httpCode < 200 || $httpCode >= 400) return null;
    return $html;
}

// ============================================================
// ৫. mlbdInlinePlayerData ডিকোড (Base64 + LCG XOR)
// ============================================================
function decodeInlinePlayerData(string $html): ?array
{
    $pattern = '/<script[^>]*id=["\']mlbdInlinePlayerData["\'][^>]*>(.*?)<\/script>/is';
    if (!preg_match($pattern, $html, $m)) return null;

    $fullTag    = $m[0];
    $base64Body = trim($m[1]);
    if ($base64Body === '') return null;

    // data-s (হেক্স সিড) ও data-r (রাউন্ড) বের করা
    $seed   = 0;
    $rounds = 0;

    if (preg_match('/data-s=["\']([0-9a-fA-F]+)["\']/', $fullTag, $sm)) {
        $seed = intval(preg_replace('/^0x/i', '', $sm[1]), 16) & 0xFFFFFFFF;
    }
    if (preg_match('/data-r=["\'](\d+)["\']/', $fullTag, $rm)) {
        $rounds = (int)$rm[1];
    }

    // Base64 ডিকোড
    $raw = base64_decode($base64Body, true);
    if ($raw === false) return null;

    // LCG কী-স্ট্রিম (x*1103515245+12345) ও XOR ডিকোড
    $state = $seed;
    $mask  = 0xFFFFFFFF;

    // data-r অনুযায়ী ওয়ার্ম-আপ
    for ($i = 0; $i < $rounds; $i++) {
        $state = (($state * 1103515245) + 12345) & $mask;
    }

    $out = '';
    $len = strlen($raw);
    for ($i = 0; $i < $len; $i++) {
        $state = (($state * 1103515245) + 12345) & $mask;
        $key   = ($state >> 16) & 0xFF;
        $out  .= chr(ord($raw[$i]) ^ $key);
    }

    $data = json_decode($out, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
        return $data;
    }
    return null;
}

// ============================================================
// ৬. <img> থেকে আসল পোস্টার বের করা
// ============================================================
function extractPosterFromImg(DOMElement $img, string $baseUrl): ?string
{
    $attrs = ['data-src', 'data-lazy-src', 'data-original', 'data-poster', 'data-img', 'data-image', 'src'];
    foreach ($attrs as $attr) {
        $val = $img->getAttribute($attr);
        if ($val && stripos($val, 'data:image/svg+xml') !== 0) {
            return toAbsoluteUrl($val, $baseUrl);
        }
    }

    $srcset = $img->getAttribute('srcset');
    if ($srcset) {
        $parts = preg_split('/\s*,\s*/', trim($srcset));
        if (!empty($parts[0])) {
            $first = preg_split('/\s+/', trim($parts[0]))[0];
            if ($first) return toAbsoluteUrl($first, $baseUrl);
        }
    }
    return null;
}

// ============================================================
// ৭. হোমপেজ/লিস্ট পেজ থেকে কার্ড সংগ্রহ
// ============================================================
function extractMovieCards(string $html, string $baseUrl): array
{
    $cards = [];
    $dom   = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xpath = new DOMXPath($dom);

    $seen  = [];
    $links = $xpath->query("//a[contains(@href, '/movie/') or contains(@href, '/series/') or contains(@href, '/anime/') or contains(@href, '/drama/')]");

    if ($links) {
        foreach ($links as $a) {
            /** @var DOMElement $a */
            $href = trim($a->getAttribute('href'));
            if ($href === '') continue;
            $fullLink = toAbsoluteUrl($href, $baseUrl);
            if (!$fullLink || isset($seen[$fullLink])) continue;

            $poster = null;
            $imgs   = $xpath->query(".//img", $a);
            if ($imgs && $imgs->length > 0) {
                $poster = extractPosterFromImg($imgs->item(0), $baseUrl);
            }
            if (!$poster) {
                $style = $a->getAttribute('style');
                if ($style && preg_match('/url\((["\']?)(.*?)\1\)/i', $style, $mm)) {
                    $poster = toAbsoluteUrl($mm[2], $baseUrl);
                }
            }

            $title = trim($a->getAttribute('title'));
            if ($title === '' && $imgs && $imgs->length > 0) {
                $title = trim($imgs->item(0)->getAttribute('alt'));
            }
            if ($title === '') {
                $titleNodes = $xpath->query(".//*[contains(@class,'title') or contains(@class,'name') or self::h2 or self::h3 or self::h4]", $a);
                if ($titleNodes && $titleNodes->length > 0) {
                    $title = trim($titleNodes->item(0)->textContent);
                }
            }
            if ($title === '') {
                $title = trim(preg_replace('/\s+/', ' ', $a->textContent));
            }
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

// ============================================================
// ৮. ভিডিও টাইপ নির্ণয়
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
// ৯. episodes[] ও sources[] নরমালাইজেশন
// ============================================================
function normalizeEpisodes(?array $inline, string $baseUrl): array
{
    $episodes = [];
    if (!$inline) return $episodes;

    $rawEpisodes = $inline['episodes'] ?? $inline['ep'] ?? null;

    if (is_array($rawEpisodes) && count($rawEpisodes) > 0) {
        // অবজেক্ট হলে অ্যারেতে রূপান্তর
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
                        if ($url) {
                            $sources[] = [
                                'label' => 'Source ' . ($sIdx + 1),
                                'url'   => $url,
                                'type'  => detectVideoType($url),
                            ];
                        }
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

            $episodes[] = [
                'title'   => trim((string)$epTitle),
                'sources' => $sources,
            ];
        }
    }

    // সরাসরি sources[] থাকলে (সিঙ্গেল মুভি)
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
            $episodes[] = [
                'title'   => $inline['title'] ?? 'Full Movie',
                'sources' => $sources,
            ];
        }
    }

    return $episodes;
}

// ============================================================
// ১০. ডিটেইল মেটা (পোস্টার, ব্যানার, বর্ণনা)
// ============================================================
function extractDetailMeta(string $html, ?array $inline, string $baseUrl, string $targetUrl): array
{
    $meta = [
        'title'       => $inline['title'] ?? null,
        'poster'      => null,
        'banner'      => null,
        'description' => null,
    ];

    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
    $xpath = new DOMXPath($dom);

    $ogImage = $xpath->query("//meta[@property='og:image']/@content");
    if ($ogImage && $ogImage->length > 0) {
        $meta['banner'] = toAbsoluteUrl($ogImage->item(0)->nodeValue, $baseUrl);
    }
    $twImage = $xpath->query("//meta[@name='twitter:image']/@content");
    if ($twImage && $twImage->length > 0 && !$meta['banner']) {
        $meta['banner'] = toAbsoluteUrl($twImage->item(0)->nodeValue, $baseUrl);
    }

    if ($inline) {
        $p = $inline['poster'] ?? $inline['image'] ?? $inline['thumbnail'] ?? null;
        if ($p) $meta['poster'] = toAbsoluteUrl($p, $baseUrl);
        $b = $inline['banner'] ?? $inline['backdrop'] ?? $inline['cover'] ?? null;
        if ($b) $meta['banner'] = toAbsoluteUrl($b, $baseUrl);
        if (!empty($inline['description'])) $meta['description'] = $inline['description'];
    }

    if (!$meta['poster']) {
        $imgs = $xpath->query("//div[contains(@class,'poster')]//img | //img[contains(@class,'poster')] | //article//img | //main//img");
        if ($imgs) {
            foreach ($imgs as $img) {
                $p = extractPosterFromImg($img, $baseUrl);
                if ($p) { $meta['poster'] = $p; break; }
            }
        }
    }

    if (!$meta['poster'] && $meta['banner']) $meta['poster'] = $meta['banner'];

    if (!$meta['title']) {
        $h1 = $xpath->query("//h1");
        if ($h1 && $h1->length > 0) $meta['title'] = trim($h1->item(0)->textContent);
        elseif (preg_match('/<title>(.*?)<\/title>/is', $html, $mm)) {
            $meta['title'] = trim(html_entity_decode($mm[1]));
        }
    }

    if (!$meta['description']) {
        $desc = $xpath->query("//meta[@name='description']/@content | //meta[@property='og:description']/@content");
        if ($desc && $desc->length > 0) $meta['description'] = trim($desc->item(0)->nodeValue);
    }

    return $meta;
}

// ============================================================
// ১১. মূল কার্যক্রম
// ============================================================
try {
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
        echo json_encode([
            'success'    => false,
            'error'      => 'টার্গেট সাইট থেকে ডেটা আনা যায়নি।',
            'source_url' => $targetUrl,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // মূল ডিকোডিং
    $inlineData = decodeInlinePlayerData($html);

    if ($isDetail) {
        $meta     = extractDetailMeta($html, $inlineData, $baseUrl, $targetUrl);
        $episodes = normalizeEpisodes($inlineData, $baseUrl);

        $videoLinks = [];
        foreach ($episodes as $ep) {
            foreach ($ep['sources'] as $src) {
                $videoLinks[] = $src['url'];
            }
        }
        $videoLinks = array_values(array_unique($videoLinks));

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
            'video_links' => $videoLinks,
            'inline_data' => $inlineData,
        ];
    } else {
        $movieCards = extractMovieCards($html, $baseUrl);

        $output = [
            'success'     => true,
            'mode'        => 'catalog',
            'source_url'  => $targetUrl,
            'scraped_at'  => date('c'),
            'total_cards' => count($movieCards),
            'movie_cards' => $movieCards,
            'video_links' => [],
            'inline_data' => $inlineData,
        ];
    }

    if (ob_get_level() > 0) ob_end_clean();
    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;

} catch (Throwable $e) {
    if (ob_get_level() > 0) ob_end_clean();
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Server error: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
