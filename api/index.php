<?php
/**
 * MovieLinkBD Scraper - Fixed index.php
 * CORS সহ, Vercel ও সাধারণ PHP হোস্টিংয়ে কাজ করবে।
 */

// ============================================================
// CORS হেডার (সবার আগে থাকতে হবে)
// ============================================================
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With');
header('Content-Type: application/json; charset=utf-8');

// প্রি-ফ্লাইট রিকোয়েস্ট হ্যান্ডল
if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// ============================================================
// এরর সরাসরি আউটপুটে না দিয়ে JSON পরিষ্কার রাখা
// ============================================================
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

// ============================================================
// কনফিগারেশন
// ============================================================
$targetUrl = 'https://3yus3s.movielinkbd.cx/';
$timeout   = 25;

// ============================================================
// cURL দিয়ে HTML ফেচ
// ============================================================
function fetchHtml(string $url, int $timeout = 25): ?string
{
    if (!function_exists('curl_init')) {
        return null;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_ENCODING       => '', // gzip/deflate অটো ডিকোড
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9,bn;q=0.8',
            'Cache-Control: no-cache',
            'Pragma: no-cache',
        ],
    ]);

    $html     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($html === false || $httpCode < 200 || $httpCode >= 400) {
        return null;
    }
    return $html;
}

// ============================================================
// mlbdInlinePlayerData বা যেকোনো JSON script থেকে ডেটা বের করা
// ============================================================
function extractInlinePlayerData(string $html): ?array
{
    // নির্দিষ্ট আইডি দিয়ে খোঁজা
    $pattern = '/<script[^>]*id=["\']mlbdInlinePlayerData["\'][^>]*>(.*?)<\/script>/is';
    if (preg_match($pattern, $html, $matches)) {
        $data = json_decode(trim($matches[1]), true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
            return $data;
        }
    }

    // ফলব্যাক: সব application/json স্ক্রিপ্ট চেক
    if (preg_match_all('/<script[^>]*type=["\']application\/json["\'][^>]*>(.*?)<\/script>/is', $html, $all)) {
        foreach ($all[1] as $raw) {
            $data = json_decode(trim($raw), true);
            if (is_array($data) && (
                isset($data['episodes']) ||
                isset($data['sources']) ||
                isset($data['title']) ||
                isset($data['poster'])
            )) {
                return $data;
            }
        }
    }

    return null;
}

// ============================================================
// HTML থেকে মুভি কার্ড / ব্যানার / পোস্টার সংগ্রহ
// ============================================================
function extractMovieCards(string $html): array
{
    $cards = [];
    $dom = new DOMDocument();
    @$dom->loadHTML('<?xml encoding="utf-8" ?>' . $html);
    $xpath = new DOMXPath($dom);

    // সম্ভাব্য কার্ড সিলেক্টর
    $queries = [
        "//div[contains(@class, 'movie-card')]",
        "//div[contains(@class, 'poster')]",
        "//div[contains(@class, 'movie')]",
        "//article",
    ];

    $nodes = null;
    foreach ($queries as $q) {
        $res = $xpath->query($q);
        if ($res && $res->length > 0) {
            $nodes = $res;
            break;
        }
    }

    if ($nodes) {
        foreach ($nodes as $node) {
            $titleNode  = $xpath->query(".//*[contains(@class, 'title') or contains(@class, 'name')]", $node)->item(0);
            $posterNode = $xpath->query(".//img", $node)->item(0);
            $linkNode   = $xpath->query(".//a", $node)->item(0);

            $poster = $posterNode
                ? ($posterNode->getAttribute('src')
                    ?: $posterNode->getAttribute('data-src')
                    ?: $posterNode->getAttribute('data-lazy-src'))
                : null;

            $title = $titleNode
                ? trim($titleNode->textContent)
                : ($posterNode ? trim($posterNode->getAttribute('alt')) : null);

            $link = $linkNode ? $linkNode->getAttribute('href') : null;

            if ($poster || $title || $link) {
                $cards[] = [
                    'title'  => $title ?: 'শিরোনাম নেই',
                    'poster' => $poster,
                    'link'   => $link,
                ];
            }
        }
    }

    // কিছু না পেলে সব ছবি (ব্যানার/পোস্টার) সংগ্রহ
    if (empty($cards)) {
        $imgs = $xpath->query("//img");
        if ($imgs) {
            foreach ($imgs as $img) {
                $src = $img->getAttribute('src') ?: $img->getAttribute('data-src');
                if ($src) {
                    $cards[] = [
                        'title'  => $img->getAttribute('alt') ?: 'ব্যানার/পোস্টার',
                        'poster' => $src,
                        'link'   => null,
                    ];
                }
            }
        }
    }

    return $cards;
}

// ============================================================
// রিকার্সিভভাবে ভিডিও URL সংগ্রহ (m3u8, mp4, sources, download_url)
// ============================================================
function collectVideoUrls($data, array &$urls): void
{
    if (is_string($data)) {
        if (
            filter_var($data, FILTER_VALIDATE_URL) &&
            (
                stripos($data, '.m3u8') !== false ||
                preg_match('/\.(mp4|mkv|webm)(\?|$)/i', $data) ||
                stripos($data, 'stream') !== false
            )
        ) {
            $urls[] = $data;
        }
        return;
    }

    if (!is_array($data)) {
        return;
    }

    foreach ($data as $key => $value) {
        if (is_string($value)) {
            $k = strtolower((string)$key);
            if (
                $k === 'url' ||
                $k === 'download_url' ||
                $k === 'file' ||
                $k === 'link' ||
                stripos($value, '.m3u8') !== false
            ) {
                if (filter_var($value, FILTER_VALIDATE_URL)) {
                    $urls[] = $value;
                }
            }
        } else {
            collectVideoUrls($value, $urls);
        }
    }
}

// ============================================================
// মূল কার্যক্রম
// ============================================================
try {
    $html = fetchHtml($targetUrl, $timeout);

    if ($html === null) {
        http_response_code(502);
        echo json_encode([
            'success'    => false,
            'error'      => 'টার্গেট ওয়েবসাইট থেকে ডেটা আনা যায়নি (সাইট ব্লক করেছে বা cURL ব্যর্থ হয়েছে)।',
            'source_url' => $targetUrl,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $inlineData = extractInlinePlayerData($html);
    $movieCards = extractMovieCards($html);

    // ভিডিও লিংক সংগ্রহ
    $videoLinks = [];
    if ($inlineData !== null) {
        collectVideoUrls($inlineData, $videoLinks);
    }
    $videoLinks = array_values(array_unique($videoLinks));

    // কার্ড না পেলে inline ডেটা থেকে অন্তত একটি কার্ড বানানো
    if (empty($movieCards) && is_array($inlineData)) {
        if (!empty($inlineData['poster']) || !empty($inlineData['title'])) {
            $movieCards[] = [
                'title'  => $inlineData['title'] ?? 'শিরোনাম নেই',
                'poster' => $inlineData['poster'] ?? null,
                'link'   => $inlineData['url'] ?? $targetUrl,
            ];
        }
    }

    echo json_encode([
        'success'      => true,
        'source_url'   => $targetUrl,
        'scraped_at'   => date('c'),
        'total_cards'  => count($movieCards),
        'total_videos' => count($videoLinks),
        'movie_cards'  => $movieCards,
        'video_links'  => $videoLinks,
        'inline_data'  => $inlineData,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Server error: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}
