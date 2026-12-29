<?php
/**
 * MovieLinkBD Scraper - index.php
 *
 * এই স্ক্রিপ্টটি https://3yus3s.movielinkbd.cx/ থেকে ডেটা (ব্যানার, পোস্টার, ভিডিও লিঙ্ক)
 * স্ক্র্যাপ করে JSON ফরম্যাটে আউটপুট দেয়।
 */

// ============================================================
// এরর দেখানোর সেটিং (ডিবাগিংয়ের জন্য)
// ============================================================
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// ============================================================
// কনফিগারেশন
// ============================================================
$targetUrl = 'https://3yus3s.movielinkbd.cx/';
$timeout = 30;

// আউটপুট হেডার
header('Content-Type: application/json; charset=utf-8');

// ============================================================
// সহায়ক ফাংশন: cURL দিয়ে HTML ফেচ করা
// ============================================================
function fetchHtml(string $url, int $timeout = 30): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
        CURLOPT_HTTPHEADER     => [
            'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
            'Accept-Language: en-US,en;q=0.9,bn;q=0.8',
        ],
    ]);
    $html = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode !== 200 || $html === false) {
        return null;
    }
    return $html;
}

// ============================================================
// সহায়ক ফাংশন: mlbdInlinePlayerData স্ক্রিপ্ট ট্যাগ থেকে JSON বের করা
// ============================================================
function extractInlinePlayerData(string $html): ?array
{
    $pattern = '/<script[^>]*id=["\']mlbdInlinePlayerData["\'][^>]*>(.*?)<\/script>/is';
    if (preg_match($pattern, $html, $matches)) {
        $jsonString = trim($matches[1]);
        $data = json_decode($jsonString, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return $data;
        }
    }
    return null;
}

// ============================================================
// সহায়ক ফাংশন: Playwright দিয়ে m3u8 ভিডিও লিঙ্ক সংগ্রহ করা
// (Vercel-এ vendor/autoload.php না থাকলে নিজে থেকেই বাদ পড়বে)
// ============================================================
function captureVideoLinksWithPlaywright(string $url): array
{
    $videoLinks = [];

    $autoload = __DIR__ . '/../vendor/autoload.php';
    if (!file_exists($autoload)) {
        return $videoLinks;
    }
    require_once $autoload;

    try {
        $context = \Playwright\Playwright::chromium(['headless' => true]);
        $page = $context->newPage();

        $page->route('**/*.m3u8', function (\Playwright\Network\RouteInterface $route) use (&$videoLinks): void {
            $requestUrl = $route->request()->url();
            if (strpos($requestUrl, '.m3u8') !== false) {
                $videoLinks[] = $requestUrl;
            }
            $route->abort();
        });

        $page->goto($url, ['waitUntil' => 'networkidle', 'timeout' => 30000]);
        usleep(3_000_000);
        $context->close();
    } catch (\Throwable $e) {
        error_log('Playwright error: ' . $e->getMessage());
    }

    return array_values(array_unique($videoLinks));
}

// ============================================================
// সহায়ক ফাংশন: হোমপেজ থেকে মুভি কার্ড (ব্যানার/পোস্টার) সংগ্রহ করা
// ============================================================
function extractMovieCards(string $html): array
{
    $cards = [];
    $dom = new DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new DOMXPath($dom);

    $nodes = $xpath->query("//div[contains(@class, 'movie-card')]");
    foreach ($nodes as $node) {
        $titleNode  = $xpath->query(".//*[contains(@class, 'title')]", $node)->item(0);
        $posterNode = $xpath->query(".//img", $node)->item(0);
        $linkNode   = $xpath->query(".//a", $node)->item(0);

        $cards[] = [
            'title'  => $titleNode ? trim($titleNode->textContent) : null,
            'poster' => $posterNode ? $posterNode->getAttribute('src') : null,
            'link'   => $linkNode ? $linkNode->getAttribute('href') : null,
        ];
    }
    return $cards;
}

// ============================================================
// মূল কার্যক্রম শুরু
// ============================================================

// ধাপ ১: HTML ফেচ করা
$html = fetchHtml($targetUrl, $timeout);
if ($html === null) {
    http_response_code(500);
    echo json_encode(['error' => 'Failed to fetch the target URL.'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ধাপ ২: mlbdInlinePlayerData থেকে ডেটা বের করা
$inlineData = extractInlinePlayerData($html);

// ধাপ ৩: হোমপেজের মুভি কার্ড (ব্যানার/পোস্টার) সংগ্রহ করা
$movieCards = extractMovieCards($html);

// ধাপ ৪: ভিডিও লিঙ্ক সংগ্রহ
$videoLinks = [];

if ($inlineData !== null) {
    if (isset($inlineData['episodes']) && is_array($inlineData['episodes'])) {
        foreach ($inlineData['episodes'] as $episode) {
            if (isset($episode['sources']) && is_array($episode['sources'])) {
                foreach ($episode['sources'] as $source) {
                    if (!empty($source['url'])) {
                        $videoLinks[] = $source['url'];
                    }
                    if (!empty($source['download_url'])) {
                        $videoLinks[] = $source['download_url'];
                    }
                }
            }
        }
    }
    if (isset($inlineData['sources']) && is_array($inlineData['sources'])) {
        foreach ($inlineData['sources'] as $source) {
            if (!empty($source['url'])) {
                $videoLinks[] = $source['url'];
            }
        }
    }
}

if (empty($videoLinks)) {
    $videoLinks = captureVideoLinksWithPlaywright($targetUrl);
}

$videoLinks = array_values(array_unique($videoLinks));

// ============================================================
// চূড়ান্ত JSON আউটপুট
// ============================================================
$output = [
    'source_url'  => $targetUrl,
    'scraped_at'  => date('c'),
    'movie_cards' => $movieCards,
    'video_links' => $videoLinks,
    'inline_data' => $inlineData,
];

echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
