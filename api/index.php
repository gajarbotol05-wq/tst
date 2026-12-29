<?php
/**
 * MovieLinkBD Scraper + Diagnostic - api/index.php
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
// URL normalization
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
// cURL fetch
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
// mlbdInlinePlayerData / data-dl ডিকোড (Base64 + LCG XOR)
// ============================================================
function decodeEncryptedPayload(string $body, int $seed, int $rounds): ?string
{
    $raw = base64_decode(trim($body), true);
    if ($raw === false) return null;

    $state = $seed & 0xFFFFFFFF;
    $mask  = 0xFFFFFFFF;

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
    return $out;
}

function decodeInlinePlayerData(string $html): ?array
{
    $pattern = '/<script[^>]*id=["\']mlbdInlinePlayerData["\'][^>]*>(.*?)<\/script>/is';
    if (!preg_match($pattern, $html, $m)) return null;

    $fullTag    = $m[0];
    $base64Body = trim($m[1]);
    if ($base64Body === '') return null;

    $seed = 0; $rounds = 0;
    if (preg_match('/data-s=["\']([0-9a-fA-F]+)["\']/', $fullTag, $sm)) {
        $seed = intval(preg_replace('/^0x/i', '', $sm[1]), 16);
    }
    if (preg_match('/data-r=["\'](\d+)["\']/', $fullTag, $rm)) {
        $rounds = (int)$rm[1];
    }

    $out = decodeEncryptedPayload($base64Body, $seed, $rounds);
    if ($out === null) return null;

    $data = json_decode($out, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($data)) {
        return $data;
    }
    return null;
}

// ============================================================
// iframe#mlbdHdFrame URL বের করা
// ============================================================
function extractHdFrameUrl(string $html, string $baseUrl): ?string
{
    if (preg_match('/<iframe[^>]*id=["\']mlbdHdFrame["\'][^>]*src=["\']([^"\']+)["\']/i', $html, $m)) {
        return toAbsoluteUrl($m[1], $baseUrl);
    }
    if (preg_match('/<iframe[^>]*src=["\']([^"\']+)["\'][^>]*id=["\']mlbdHdFrame["\']/i', $html, $m)) {
        return toAbsoluteUrl($m[1], $baseUrl);
    }
    return null;
}

// ============================================================
// __PD2 অবজেক্ট বের করা (brace matching)
// ============================================================
function extractJsonObject(string $str, int $startPos): ?string
{
    $len = strlen($str);
    if ($startPos >= $len) return null;

    $startChar = $str[$startPos] ?? '';
    if ($startChar !== '{' && $startChar !== '[') return null;

    $openChar  = $startChar;
    $closeChar = ($startChar === '{') ? '}' : ']';

    $depth = 0;
    $inString = false;
    $escape = false;

    for ($i = $startPos; $i < $len; $i++) {
        $ch = $str[$i];

        if ($inString) {
            if ($escape) {
                $escape = false;
            } elseif ($ch === '\\') {
                $escape = true;
            } elseif ($ch === '"') {
                $inString = false;
            }
            continue;
        }

        if ($ch === '"') {
            $inString = true;
            continue;
        }

        if ($ch === $openChar) {
            $depth++;
        } elseif ($ch === $closeChar) {
            $depth--;
            if ($depth === 0) {
                return substr($str, $startPos, $i - $startPos + 1);
            }
        }
    }
    return null;
}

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

// ============================================================
// ভিডিও টাইপ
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
// রিকার্সিভভাবে সব ভিডিও লিংক ও ডাউনলোড লিংক খোঁজা
// ============================================================
function extractAllVideoSources($data, string $baseUrl): array
{
    $sources = [];

    $walk = function ($node, string $parentKey = '') use (&$walk, &$sources, $baseUrl) {
        if (is_string($node)) {
            $u = toAbsoluteUrl($node, $baseUrl);
            if ($u && (
                stripos($u, '.m3u8') !== false ||
                preg_match('/\.(mp4|mkv|webm)(\?|$)/i', $u) ||
                stripos($u, '/stream/') !== false ||
                stripos($u, 'embed') !== false
            )) {
                $label = $parentKey !== '' ? ucfirst($parentKey) : 'Stream';
                $sources[] = [
                    'label' => $label,
                    'url'   => $u,
                    'type'  => detectVideoType($u),
                ];
            }
            return;
        }

        if (!is_array($node)) return;

        foreach ($node as $k => $v) {
            if (is_string($k) && !is_numeric($k)) {
                $lower = strtolower($k);
                if (
                    $lower === 'url' || $lower === 'file' || $lower === 'link' ||
                    $lower === 'download_url' || $lower === 'download' ||
                    $lower === 'src' || $lower === 'stream_url'
                ) {
                    if (is_string($v)) {
                        $u = toAbsoluteUrl($v, $baseUrl);
                        if ($u) {
                            $label = $lower === 'download_url' || $lower === 'download'
                                ? 'Download'
                                : 'Stream';
                            $sources[] = [
                                'label' => $label,
                                'url'   => $u,
                                'type'  => detectVideoType($u),
                            ];
                        }
                    }
                }
            }
            $walk($v, is_string($k) ? $k : $parentKey);
        }
    };

    $walk($data);

    // ডুপ্লিকেট বাদ
    $seen = [];
    $unique = [];
    foreach ($sources as $s) {
        if (!isset($seen[$s['url']])) {
            $seen[$s['url']] = true;
            $unique[] = $s;
        }
    }
    return $unique;
}

// ============================================================
// এপিসোড নরমালাইজ
// ============================================================
function normalizeEpisodes(?array $pd2, ?array $inline, string $baseUrl): array
{
    $episodes = [];

    $sourcesToProcess = [
        $pd2,
        $inline,
    ];

    foreach ($sourcesToProcess as $data) {
        if (!$data) continue;

        $rawEpisodes = $data['episodes'] ?? $data['ep'] ?? $data['items'] ?? null;

        if (is_array($rawEpisodes) && count($rawEpisodes) > 0) {
            if (array_keys($rawEpisodes) !== range(0, count($rawEpisodes) - 1)) {
                $rawEpisodes = array_values($rawEpisodes);
            }

            foreach ($rawEpisodes as $i => $ep) {
                if (!is_array($ep)) continue;
                $epTitle = $ep['label'] ?? $ep['title'] ?? $ep['name'] ?? ('Episode ' . ($i + 1));
                $epSources = extractAllVideoSources($ep, $baseUrl);

                // সরাসরি ep['sources'] থাকলে সেটিও প্রসেস
                if (isset($ep['sources']) && is_array($ep['sources'])) {
                    foreach ($ep['sources'] as $sIdx => $s) {
                        if (is_array($s)) {
                            $url = $s['url'] ?? $s['file'] ?? $s['link'] ?? $s['src'] ?? '';
                            $url = toAbsoluteUrl($url, $baseUrl);
                            if ($url) {
                                $epSources[] = [
                                    'label' => $s['quality'] ?? $s['label'] ?? $s['name'] ?? ('Source ' . ($sIdx + 1)),
                                    'url'   => $url,
                                    'type'  => detectVideoType($url),
                                ];
                            }
                        }
                    }
                }

                // ডুপ্লিকেট বাদ
                $seen = [];
                $uniq = [];
                foreach ($epSources as $s) {
                    if (!isset($seen[$s['url']])) {
                        $seen[$s['url']] = true;
                        $uniq[] = $s;
                    }
                }

                $episodes[] = [
                    'title'   => trim((string)$epTitle),
                    'sources' => $uniq,
                ];
            }

            if (!empty($episodes)) return $episodes;
        }
    }

    // কোনো episodes[] না থাকলে পুরো ডেটা থেকে রিকার্সিভভাবে সোর্স বের করা
    foreach ($sourcesToProcess as $data) {
        if (!$data) continue;
        $all = extractAllVideoSources($data, $baseUrl);
        if (!empty($all)) {
            $episodes[] = [
                'title'   => $data['title'] ?? 'Full Movie',
                'sources' => $all,
            ];
            return $episodes;
        }
    }

    return $episodes;
}

// ============================================================
// ভিডিও প্রক্সি
// ============================================================
function proxyVideo(string $url, string $referer): void
{
    $host = parse_url($url, PHP_URL_HOST);
    $allowedHosts = ['movielinkbd', 'dramalinkbd', 'fsldownload', 'movielinkapp', 'dramalinkbd.tv'];
    $ok = false;
    foreach ($allowedHosts as $h) {
        if ($host && stripos($host, $h) !== false) {
            $ok = true;
            break;
        }
    }
    if (!$ok) {
        http_response_code(403);
        exit('Forbidden host');
    }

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
// মেটা এক্সট্রাকশন
// ============================================================
function extractDetailMeta(string $html, ?array $inline, string $baseUrl): array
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
            if ($title === '' && $imgs && $imgs->length > 0) {
                $title = trim($imgs->item(0)->getAttribute('alt'));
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
    // প্রক্সি মোড
    if (isset($_GET['proxy'])) {
        $proxyUrl = base64_decode($_GET['proxy'], true);
        if (!$proxyUrl) {
            http_response_code(400);
            exit('Invalid proxy');
        }
        $referer = $_GET['referer'] ?? $baseUrl . '/';
        header_remove('Content-Type');
        proxyVideo($proxyUrl, $referer);
    }

    $requestedPath = isset($_GET['url']) ? trim((string)$_GET['url']) : '';

    // ========================================================
    // ডায়াগনস্টিক মোড (?diag=1)
    // ========================================================
    if (isset($_GET['diag']) && $requestedPath !== '') {
        $targetUrl = toAbsoluteUrl($requestedPath, $baseUrl);
        $html = fetchHtml($targetUrl, $timeout);

        $inlineData = $html ? decodeInlinePlayerData($html) : null;
        $frameUrl   = $html ? extractHdFrameUrl($html, $baseUrl) : null;
        $frameHtml  = $frameUrl ? fetchHtml($frameUrl, $timeout) : null;
        $pd2Data    = $frameHtml ? extractPD2Data($frameHtml) : null;

        // স্ক্রিপ্ট ট্যাগে data-dl / data-s / data-r খোঁজা
        $dataDlInfo = [];
        foreach ([$html, $frameHtml] as $idx => $content) {
            if (!$content) continue;
            if (preg_match_all('/<script[^>]*([^>]*)>(.*?)<\/script>/is', $content, $allScripts, PREG_SET_ORDER)) {
                foreach ($allScripts as $sc) {
                    $attrs = $sc[1];
                    if (stripos($attrs, 'data-dl') !== false || stripos($attrs, 'data-s=') !== false || stripos($attrs, '__PD2') !== false || stripos($sc[2], '__PD2') !== false) {
                        $dataDlInfo[] = [
                            'source'      => $idx === 0 ? 'main_page' : 'iframe_page',
                            'attrs'       => substr(trim($attrs), 0, 300),
                            'body_length' => strlen($sc[2]),
                            'body_head'   => substr(trim($sc[2]), 0, 300),
                        ];
                    }
                }
            }
        }

        if (ob_get_level() > 0) ob_end_clean();
        echo json_encode([
            'diag' => true,
            'main_len' => $html ? strlen($html) : 0,
            'frame_url' => $frameUrl,
            'frame_len' => $frameHtml ? strlen($frameHtml) : 0,
            'frame_title' => ($frameHtml && preg_match('/<title>(.*?)<\/title>/is', $frameHtml, $tm)) ? trim($tm[1]) : null,
            'inline_decoded' => $inlineData,
            'pd2_found' => $pd2Data !== null,
            'pd2_keys' => $pd2Data ? array_keys($pd2Data) : [],
            'pd2_preview' => $pd2Data ? json_decode(substr(json_encode($pd2Data, JSON_UNESCAPED_UNICODE), 0, 1500), true) : null,
            'special_scripts' => $dataDlInfo,
            'frame_body_head' => $frameHtml ? substr(preg_replace('/\s+/', ' ', strip_tags($frameHtml)), 0, 500) : null,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // ========================================================
    // স্বাভাবিক মোড
    // ========================================================
    $isDetail = $requestedPath !== '';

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
        echo json_encode([
            'success' => false,
            'error'   => 'Failed to fetch target site.',
            'source_url' => $targetUrl,
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $inlineData = decodeInlinePlayerData($html);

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
        $meta     = extractDetailMeta($html, $inlineData, $baseUrl);
        $episodes = normalizeEpisodes($pd2Data, $inlineData, $baseUrl);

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
    echo json_encode([
        'success' => false,
        'error'   => 'Server error: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
