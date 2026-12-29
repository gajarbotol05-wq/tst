<?php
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

// ---------- URL normalization ----------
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

// ---------- cURL fetch ----------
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

// ---------- Inline player decode (Base64 + LCG XOR) ----------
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

// ---------- Extract __PD2 JSON (brace-matching) ----------
function extractPD2Data(string $html): ?array
{
    if (!preg_match_all('/<script[^>]*>(.*?)<\/script>/is', $html, $scripts)) {
        return null;
    }
    foreach ($scripts[1] as $scriptContent) {
        if (!preg_match('/(?:window\.)?__PD2\s*=\s*/', $scriptContent, $m)) {
            continue;
        }
        $startPos = strpos($scriptContent, $m[0]) + strlen($m[0]);
        $jsonStr  = extractJsonObject($scriptContent, $startPos);
        if ($jsonStr === null) continue;
        $data = json_decode($jsonStr, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
            return $data;
        }
    }
    return null;
}

function extractJsonObject(string $str, int $startPos): ?string
{
    $len = strlen($str);
    if ($startPos >= $len) return null;
    $startChar = $str[$startPos];
    if ($startChar !== '{' && $startChar !== '[') return null;
    $openChar  = $startChar;
    $closeChar = ($startChar === '{') ? '}' : ']';
    $depth = 0; $inString = false; $escape = false;

    for ($i = $startPos; $i < $len; $i++) {
        $ch = $str[$i];
        if ($inString) {
            if ($escape) $escape = false;
            elseif ($ch === '\\') $escape = true;
            elseif ($ch === '"') $inString = false;
            continue;
        }
        if ($ch === '"') { $inString = true; continue; }
        if ($ch === $openChar) $depth++;
        elseif ($ch === $closeChar) {
            $depth--;
            if ($depth === 0) {
                return substr($str, $startPos, $i - $startPos + 1);
            }
        }
    }
    return null;
}

function extractHdFrameUrl(string $html, string $baseUrl): ?string
{
    if (preg_match('/<iframe[^>]*id=["\']mlbdHdFrame["\'][^>]*src=["\']([^"\']+)["\']/i', $html, $m)) {
        return toAbsoluteUrl($m[1], $baseUrl);
    }
    return null;
}

function detectVideoType(string $url): string
{
    $u = strtolower($url);
    if (strpos($u, '.m3u8') !== false) return 'hls';
    if (preg_match('/\.(mp4|mkv|webm)(\?|$)/', $u)) return 'direct';
    if (strpos($u, 'youtube.com') !== false || strpos($u, 'youtu.be') !== false) return 'youtube';
    return 'embed';
}

// ============================================================
// KEY FIX: Recursively extract all video URLs from __PD2
// ============================================================
function extractAllVideoSources(array $pd2, string $baseUrl): array
{
    $allSources = [];

    // Direct sources array
    if (isset($pd2['sources']) && is_array($pd2['sources'])) {
        $allSources = array_merge($allSources, parseSourceArray($pd2['sources'], $baseUrl));
    }

    // Episodes array
    if (isset($pd2['episodes']) && is_array($pd2['episodes'])) {
        foreach ($pd2['episodes'] as $ep) {
            if (!is_array($ep)) continue;
            $rawSources = $ep['sources'] ?? $ep['servers'] ?? $ep['links'] ?? $ep['streams'] ?? [];
            if (is_array($rawSources)) {
                $allSources = array_merge($allSources, parseSourceArray($rawSources, $baseUrl));
            }
            // Some episodes store URL directly
            if (isset($ep['url'])) {
                $u = toAbsoluteUrl($ep['url'], $baseUrl);
                if ($u) $allSources[] = ['label' => 'Stream', 'url' => $u, 'type' => detectVideoType($u)];
            }
        }
    }

    // Recursive search anywhere in the object for m3u8/mp4 URLs
    array_walk_recursive($pd2, function($value, $key) use (&$allSources, $baseUrl) {
        if (is_string($value)) {
            $u = toAbsoluteUrl($value, $baseUrl);
            if ($u && (stripos($u, '.m3u8') !== false || preg_match('/\.(mp4|mkv|webm)(\?|$)/i', $u))) {
                $allSources[] = ['label' => ucfirst($key), 'url' => $u, 'type' => detectVideoType($u)];
            }
        }
    });

    // Deduplicate by URL
    $seen = [];
    $unique = [];
    foreach ($allSources as $s) {
        if (!isset($seen[$s['url']])) {
            $seen[$s['url']] = true;
            $unique[] = $s;
        }
    }
    return $unique;
}

function parseSourceArray(array $sources, string $baseUrl): array
{
    $result = [];
    foreach ($sources as $sIdx => $src) {
        if (is_string($src)) {
            $url = toAbsoluteUrl($src, $baseUrl);
            if ($url) $result[] = ['label' => 'Source ' . ($sIdx + 1), 'url' => $url, 'type' => detectVideoType($url)];
        } elseif (is_array($src)) {
            $url = $src['url'] ?? $src['file'] ?? $src['link'] ?? $src['src'] ?? $src['stream_url'] ?? '';
            $url = toAbsoluteUrl($url, $baseUrl);
            if ($url) {
                $result[] = [
                    'label' => $src['quality'] ?? $src['label'] ?? $src['name'] ?? ('Source ' . ($sIdx + 1)),
                    'url'   => $url,
                    'type'  => detectVideoType($url),
                ];
            }
            $dl = $src['download_url'] ?? $src['download'] ?? '';
            $dl = toAbsoluteUrl($dl, $baseUrl);
            if ($dl && $dl !== $url) {
                $result[] = [
                    'label' => ($src['quality'] ?? $src['label'] ?? 'Download') . ' (Download)',
                    'url'   => $dl,
                    'type'  => detectVideoType($dl),
                ];
            }
        }
    }
    return $result;
}

function normalizeEpisodes(?array $pd2, ?array $inline, string $baseUrl): array
{
    $episodes = [];

    // Try PD2 first
    if ($pd2 !== null) {
        $rawEpisodes = $pd2['episodes'] ?? $pd2['ep'] ?? $pd2['items'] ?? null;

        if (is_array($rawEpisodes) && count($rawEpisodes) > 0) {
            if (array_keys($rawEpisodes) !== range(0, count($rawEpisodes) - 1)) {
                $rawEpisodes = array_values($rawEpisodes);
            }
            foreach ($rawEpisodes as $i => $ep) {
                if (!is_array($ep)) continue;
                $epTitle = $ep['label'] ?? $ep['title'] ?? $ep['name'] ?? ('Episode ' . ($i + 1));
                $sources = parseSourceArray($ep['sources'] ?? $ep['servers'] ?? $ep['links'] ?? $ep['streams'] ?? [], $baseUrl);
                if (empty($sources) && isset($ep['url'])) {
                    $u = toAbsoluteUrl($ep['url'], $baseUrl);
                    if ($u) $sources[] = ['label' => 'Stream', 'url' => $u, 'type' => detectVideoType($u)];
                }
                $episodes[] = ['title' => trim((string)$epTitle), 'sources' => $sources];
            }
        }
    }

    // Fallback: if episodes empty but sources exist directly in PD2
    if (empty($episodes) && $pd2 !== null && isset($pd2['sources']) && is_array($pd2['sources'])) {
        $sources = parseSourceArray($pd2['sources'], $baseUrl);
        if (!empty($sources)) {
            $episodes[] = ['title' => $pd2['title'] ?? 'Full Movie', 'sources' => $sources];
        }
    }

    // Final fallback: recursive extraction from PD2
    if (empty($episodes) && $pd2 !== null) {
        $allSources = extractAllVideoSources($pd2, $baseUrl);
        if (!empty($allSources)) {
            $episodes[] = ['title' => 'Full Movie', 'sources' => $allSources];
        }
    }

    // Fallback to inline data
    if (empty($episodes) && $inline !== null) {
        $rawEpisodes = $inline['episodes'] ?? $inline['ep'] ?? $inline['items'] ?? null;
        if (is_array($rawEpisodes) && count($rawEpisodes) > 0) {
            foreach ($rawEpisodes as $i => $ep) {
                if (!is_array($ep)) continue;
                $epTitle = $ep['label'] ?? $ep['title'] ?? $ep['name'] ?? ('Episode ' . ($i + 1));
                $sources = parseSourceArray($ep['sources'] ?? $ep['servers'] ?? $ep['links'] ?? [], $baseUrl);
                $episodes[] = ['title' => trim((string)$epTitle), 'sources' => $sources];
            }
        }
        if (empty($episodes) && isset($inline['sources']) && is_array($inline['sources'])) {
            $sources = parseSourceArray($inline['sources'], $baseUrl);
            if (!empty($sources)) {
                $episodes[] = ['title' => $inline['title'] ?? 'Full Movie', 'sources' => $sources];
            }
        }
    }

    return $episodes;
}

function proxyVideo(string $url, string $referer): void
{
    $host = parse_url($url, PHP_URL_HOST);
    $allowedHosts = ['movielinkbd', 'dramalinkbd', 'fsldownload', 'movielinkapp', 'dramalinkbd.tv'];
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
                'title'    => $title !== '' ? $title : 'Unknown',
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
// MAIN
// ============================================================
try {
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
            throw new Exception('Unauthorized domain');
        }
    } else {
        $targetUrl = rtrim($baseUrl, '/') . '/';
    }

    $html = fetchHtml($targetUrl, $timeout);
    if ($html === null) {
        if (ob_get_level() > 0) ob_end_clean();
        http_response_code(502);
        echo json_encode(['success' => false, 'error' => 'Failed to fetch target site.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // Step 1: decode inline player data
    $inlineData = decodeInlinePlayerData($html);

    // Step 2: always follow iframe#mlbdHdFrame
    $pd2Data = null;
    $hdFrameUrl = extractHdFrameUrl($html, $baseUrl);
    if ($hdFrameUrl) {
        $frameHtml = fetchHtml($hdFrameUrl, $timeout);
        if ($frameHtml !== null) {
            $pd2Data = extractPD2Data($frameHtml);
            if ($pd2Data === null) {
                $pd2Data = decodeInlinePlayerData($frameHtml);
            }
        }
    }

    if ($isDetail) {
        $meta = extractDetailMeta($html, $inlineData, $baseUrl);
        $episodes = normalizeEpisodes($pd2Data, $inlineData, $baseUrl);

        // Build proxy URLs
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
            'title'       => $meta['title'] ?: 'Unknown',
            'poster'      => $meta['poster'],
            'banner'      => $meta['banner'] ?: $meta['poster'],
            'description' => $meta['description'],
            'episodes'    => $episodes,
            'video_links' => array_values(array_unique($videoLinks)),
            'debug'       => [
                'inline_decoded'    => $inlineData !== null,
                'pd2_found'         => $pd2Data !== null,
                'hd_frame_followed' => $hdFrameUrl !== null,
            ],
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
