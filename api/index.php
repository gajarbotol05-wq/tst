<?php
/**
 * MovieLinkBD Scraper + Secure HLS Proxy - api/index.php
 */

while (ob_get_level() > 0) {
    ob_end_clean();
}

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Range');
header('Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges');

if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);

$baseUrl = 'https://3yus3s.movielinkbd.cx';
$siteOrigin = 'https://3yus3s.movielinkbd.cx';
$timeout = 20;

// ============================================================
// URL helpers
// ============================================================
function toAbsoluteUrl(?string $url, string $baseUrl): ?string
{
    if ($url === null) return null;
    $url = trim($url);
    if ($url === '') return null;
    if (stripos($url, 'data:') === 0) return null;
    if (stripos($url, 'javascript:') === 0) return null;
    if (strpos($url, '//') === 0) return 'https:' . $url;
    if (preg_match('#^https?://#i', $url)) return $url;
    return rtrim($baseUrl, '/') . '/' . ltrim($url, '/');
}

function resolveUrl(string $rel, string $base): string
{
    $rel = trim($rel);
    if ($rel === '') return '';
    if (preg_match('#^https?://#i', $rel)) return $rel;
    if (strpos($rel, '//') === 0) return 'https:' . $rel;

    $p = parse_url($base);
    if (!$p || empty($p['scheme']) || empty($p['host'])) return $rel;

    $origin = $p['scheme'] . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (strpos($rel, '/') === 0) return $origin . $rel;

    $dir = isset($p['path']) ? preg_replace('#/[^/]*$#', '/', $p['path']) : '/';
    if ($dir === '') $dir = '/';

    $full = $dir . $rel;
    $parts = [];
    foreach (explode('/', $full) as $seg) {
        if ($seg === '' || $seg === '.') continue;
        if ($seg === '..') {
            array_pop($parts);
        } else {
            $parts[] = $seg;
        }
    }
    return $origin . '/' . implode('/', $parts);
}

function buildProxyUrl(string $targetUrl, string $referer): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host   = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path   = strtok($_SERVER['REQUEST_URI'] ?? '/api/index.php', '?');
    $proxyBase = $scheme . '://' . $host . $path;

    return $proxyBase . '?proxy=' . urlencode(base64_encode($targetUrl))
        . '&referer=' . urlencode($referer);
}

// ============================================================
// Fetch HTML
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
        ],
    ]);

    $html     = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($html === false || $httpCode < 200 || $httpCode >= 400) return null;
    return $html;
}

// ============================================================
// Decode inline player payload (Base64 + LCG XOR)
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
    return (json_last_error() === JSON_ERROR_NONE && is_array($data)) ? $data : null;
}

// ============================================================
// Iframe & __PD2 extraction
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
// Video source extraction
// ============================================================
function detectVideoType(string $url): string
{
    $u = strtolower($url);
    if (strpos($u, '.m3u8') !== false) return 'hls';
    if (strpos($u, '/m/') !== false) return 'hls';
    if (strpos($u, 'workers.dev') !== false) return 'hls';
    if (preg_match('/\.(mp4|mkv|webm)(\?|$)/', $u)) return 'direct';
    if (strpos($u, 'youtube.com') !== false || strpos($u, 'youtu.be') !== false) return 'youtube';
    return 'embed';
}

function isLikelyMediaUrl(string $url): bool
{
    $u = strtolower($url);
    if (preg_match('/\.(jpg|jpeg|png|gif|webp|svg|css|js|woff2?|ico)(\?|$)/', $u)) {
        return false;
    }
    if (stripos($u, 'img.movielinkapp.com') !== false) return false;

    if (
        stripos($u, '.m3u8') !== false ||
        preg_match('/\.(mp4|mkv|webm)(\?|$)/', $u) ||
        stripos($u, 'workers.dev') !== false ||
        stripos($u, 'stream') !== false ||
        stripos($u, 'hls') !== false ||
        stripos($u, '/m/') !== false ||
        stripos($u, 'embed') !== false
    ) {
        return true;
    }
    return false;
}

function extractSourcesFromArray(array $data, string $baseUrl): array
{
    $sources = [];
    $add = function (string $url, string $label, string $forcedType = '') use (&$sources, $baseUrl) {
        $abs = toAbsoluteUrl($url, $baseUrl);
        if (!$abs || !isLikelyMediaUrl($abs)) return;
        $sources[] = [
            'label' => $label,
            'url'   => $abs,
            'type'  => $forcedType !== '' ? $forcedType : detectVideoType($abs),
        ];
    };

    if (isset($data['master']) && is_string($data['master']) && trim($data['master']) !== '') {
        $add($data['master'], 'HLS Master', 'hls');
    }

    if (isset($data['hlsPool'])) {
        $pool = $data['hlsPool'];
        if (is_array($pool)) {
            $idx = 1;
            foreach ($pool as $k => $v) {
                if (is_string($v)) {
                    $add($v, 'HLS Pool ' . $idx, 'hls');
                    $idx++;
                } elseif (is_array($v)) {
                    $sources = array_merge($sources, extractSourcesFromArray($v, $baseUrl));
                }
            }
        } elseif (is_string($pool)) {
            $add($pool, 'HLS Pool', 'hls');
        }
    }

    if (isset($data['mp4'])) {
        $mp4 = $data['mp4'];
        if (is_string($mp4) && trim($mp4) !== '') {
            $add($mp4, 'MP4 Direct', 'direct');
        } elseif (is_array($mp4)) {
            foreach ($mp4 as $k => $v) {
                if (is_string($v) && trim($v) !== '') {
                    $label = is_string($k) ? ($k . ' MP4') : 'MP4 Direct';
                    $add($v, $label, 'direct');
                } elseif (is_array($v)) {
                    $sources = array_merge($sources, extractSourcesFromArray($v, $baseUrl));
                }
            }
        }
    }

    $sourceKeys = ['sources', 'servers', 'links', 'streams', 'stream'];
    foreach ($sourceKeys as $sk) {
        if (isset($data[$sk]) && is_array($data[$sk])) {
            foreach ($data[$sk] as $sIdx => $s) {
                if (is_string($s)) {
                    $add($s, 'Source ' . ($sIdx + 1));
                } elseif (is_array($s)) {
                    $url = $s['url'] ?? $s['file'] ?? $s['link'] ?? $s['src'] ?? $s['stream_url'] ?? '';
                    if (is_string($url) && trim($url) !== '') {
                        $label = $s['quality'] ?? $s['label'] ?? $s['name'] ?? ('Source ' . ($sIdx + 1));
                        $add($url, (string)$label);
                    }
                    $dl = $s['download_url'] ?? $s['download'] ?? '';
                    if (is_string($dl) && trim($dl) !== '') {
                        $label = ($s['quality'] ?? $s['label'] ?? 'Download') . ' (Download)';
                        $add($dl, (string)$label);
                    }
                }
            }
        }
    }

    // direct url/file keys
    foreach (['url', 'file', 'link', 'src', 'stream_url', 'playlist'] as $k) {
        if (isset($data[$k]) && is_string($data[$k]) && trim($data[$k]) !== '') {
            $add($data[$k], ucfirst($k));
        }
    }

    // Deduplicate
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

function normalizeEpisodes(?array $pd2, ?array $inline, string $baseUrl): array
{
    $episodes = [];

    foreach ([$pd2, $inline] as $data) {
        if (!$data) continue;

        $rawEpisodes = $data['episodes'] ?? $data['ep'] ?? $data['items'] ?? null;

        if (is_array($rawEpisodes) && count($rawEpisodes) > 0) {
            if (array_keys($rawEpisodes) !== range(0, count($rawEpisodes) - 1)) {
                $rawEpisodes = array_values($rawEpisodes);
            }

            $topSources = extractSourcesFromArray($data, $baseUrl);

            foreach ($rawEpisodes as $i => $ep) {
                if (!is_array($ep)) continue;

                $epTitle = $ep['label'] ?? $ep['title'] ?? $ep['name'] ?? ('Episode ' . ($i + 1));
                $epSources = extractSourcesFromArray($ep, $baseUrl);

                // If episode has no own source, attach top-level master/mp4/hlsPool
                if (empty($epSources) && !empty($topSources)) {
                    $epSources = $topSources;
                }

                $episodes[] = [
                    'title'   => trim((string)$epTitle),
                    'sources' => $epSources,
                ];
            }
            if (!empty($episodes)) return $episodes;
        }
    }

    // No episodes array: use top-level master/mp4/hlsPool
    foreach ([$pd2, $inline] as $data) {
        if (!$data) continue;
        $topSources = extractSourcesFromArray($data, $baseUrl);
        if (!empty($topSources)) {
            $episodes[] = [
                'title'   => $data['title'] ?? 'Full Movie',
                'sources' => $topSources,
            ];
            return $episodes;
        }
    }

    return $episodes;
}

// ============================================================
// HLS M3U8 Rewriter
// ============================================================
function rewriteM3u8(string $content, string $playlistUrl, string $referer): string
{
    $lines = preg_split('/\r\n|\r|\n/', $content);
    $out = [];

    foreach ($lines as $line) {
        $trim = trim($line);
        if ($trim === '') {
            $out[] = '';
            continue;
        }

        if ($trim[0] === '#') {
            // Rewrite URI="..." inside tags (#EXT-X-KEY, #EXT-X-MAP, #EXT-X-MEDIA, etc.)
            $rewrittenLine = preg_replace_callback('/URI="([^"]+)"/i', function ($m) use ($playlistUrl, $referer) {
                $abs = resolveUrl($m[1], $playlistUrl);
                return 'URI="' . buildProxyUrl($abs, $referer) . '"';
            }, $line);
            $out[] = $rewrittenLine;
        } else {
            $abs = resolveUrl($trim, $playlistUrl);
            $out[] = buildProxyUrl($abs, $referer);
        }
    }

    return implode("\n", $out);
}

// ============================================================
// Video Proxy (with HLS m3u8 rewriting)
// ============================================================
function proxyVideo(string $targetUrl, string $referer): void
{
    $scheme = parse_url($targetUrl, PHP_URL_SCHEME);
    $host   = parse_url($targetUrl, PHP_URL_HOST);
    if (!in_array(strtolower((string)$scheme), ['http', 'https'], true) || !$host) {
        http_response_code(400);
        exit('Invalid URL');
    }
    // Basic SSRF protection
    $ip = gethostbyname($host);
    if ($ip && filter_var($ip, FILTER_VALIDATE_IP) && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
        http_response_code(403);
        exit('Forbidden');
    }

    $reqHeaders = [
        'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Safari/537.36',
        'Accept: */*',
        'Referer: ' . $referer,
        'Origin: https://3yus3s.movielinkbd.cx',
    ];
    if (!empty($_SERVER['HTTP_RANGE'])) {
        $reqHeaders[] = 'Range: ' . $_SERVER['HTTP_RANGE'];
    }

    $statusCode   = 200;
    $contentType  = 'application/octet-stream';
    $contentRange = '';
    $acceptRanges = '';
    $contentLen   = '';
    $headersSent  = false;
    $isPlaylist   = false;
    $buffer       = '';

    $sendHeaders = function () use (&$statusCode, &$contentType, &$contentRange, &$acceptRanges, &$contentLen, &$headersSent, $isPlaylist) {
        if ($headersSent) return;
        $headersSent = true;
        http_response_code($statusCode);
        if ($isPlaylist) {
            header('Content-Type: application/vnd.apple.mpegurl; charset=utf-8');
            header('Cache-Control: no-cache');
        } else {
            if ($contentType !== '') header('Content-Type: ' . $contentType);
            if ($contentRange !== '') header('Content-Range: ' . $contentRange);
            if ($acceptRanges !== '') header('Accept-Ranges: ' . $acceptRanges);
            if ($contentLen !== '') header('Content-Length: ' . $contentLen);
        }
        header('Access-Control-Allow-Origin: *');
        header('Access-Control-Expose-Headers: Content-Length, Content-Range, Accept-Ranges');
    };

    $ch = curl_init($targetUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS      => 5,
        CURLOPT_TIMEOUT        => 0,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_USERAGENT      => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36',
        CURLOPT_HTTPHEADER     => $reqHeaders,
        CURLOPT_HEADERFUNCTION => function ($ch, $headerLine) use (&$statusCode, &$contentType, &$contentRange, &$acceptRanges, &$contentLen) {
            $len = strlen($headerLine);
            $h = trim($headerLine);
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) {
                $statusCode = (int)$m[1];
            } elseif (stripos($h, 'Content-Type:') === 0) {
                $contentType = trim(substr($h, 13));
            } elseif (stripos($h, 'Content-Range:') === 0) {
                $contentRange = trim(substr($h, 13));
            } elseif (stripos($h, 'Accept-Ranges:') === 0) {
                $acceptRanges = trim(substr($h, 14));
            } elseif (stripos($h, 'Content-Length:') === 0) {
                $contentLen = trim(substr($h, 15));
            }
            return $len;
        },
        CURLOPT_WRITEFUNCTION  => function ($ch, $chunk) use (&$isPlaylist, &$buffer, &$headersSent, $sendHeaders, &$contentType, $targetUrl) {
            if (!$headersSent) {
                $ct = strtolower($contentType);
                if (
                    strpos($ct, 'mpegurl') !== false ||
                    strpos($ct, 'm3u8') !== false ||
                    (strpos($ct, 'text/plain') !== false && (stripos($targetUrl, '/m/') !== false || stripos($targetUrl, 'master') !== false || stripos($targetUrl, '.m3u8') !== false))
                ) {
                    $isPlaylist = true;
                }
                $sendHeaders();
            }

            if ($isPlaylist) {
                $buffer .= $chunk;
            } else {
                echo $chunk;
                @flush();
            }
            return strlen($chunk);
        },
    ]);

    $ok = curl_exec($ch);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($ok === false) {
        if (!$headersSent) {
            http_response_code(502);
            echo 'Proxy fetch failed: ' . $curlErr;
        }
        exit;
    }

    if ($isPlaylist) {
        $rewritten = rewriteM3u8($buffer, $targetUrl, $referer);
        header('Content-Length: ' . strlen($rewritten));
        echo $rewritten;
    }
    exit;
}

// ============================================================
// Detail & catalog meta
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
    // 1. Proxy mode
    if (isset($_GET['proxy'])) {
        $proxyUrl = base64_decode($_GET['proxy'], true);
        if (!$proxyUrl) {
            http_response_code(400);
            exit('Invalid proxy URL');
        }
        $referer = $_GET['referer'] ?? ($siteOrigin . '/');
        proxyVideo($proxyUrl, $referer);
    }

    $requestedPath = isset($_GET['url']) ? trim((string)$_GET['url']) : '';
    $isDetail      = $requestedPath !== '';

    header('Content-Type: application/json; charset=utf-8');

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
        http_response_code(502);
        echo json_encode(['success' => false, 'error' => 'Failed to fetch target site.'], JSON_UNESCAPED_UNICODE);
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
        $meta     = extractDetailMeta($html, $pd2Data ?? $inlineData, $baseUrl);
        $episodes = normalizeEpisodes($pd2Data, $inlineData, $baseUrl);

        // Replace every source URL with our own proxy URL
        foreach ($episodes as &$ep) {
            foreach ($ep['sources'] as &$src) {
                $origUrl = $src['url'];
                $proxyUrl = buildProxyUrl($origUrl, $siteOrigin . '/');
                $src['url']       = $proxyUrl;
                $src['proxy_url'] = $proxyUrl;
                unset($src['original_url']);
            }
        }
        unset($ep, $src);

        $videoLinks = [];
        foreach ($episodes as $ep) {
            foreach ($ep['sources'] as $src) {
                $videoLinks[] = $src['url'];
            }
        }

        $output = [
            'success'     => true,
            'mode'        => 'detail',
            'source_url'  => $targetUrl,
            'scraped_at'  => date('c'),
            'title'       => $meta['title'] ?: ($pd2Data['title'] ?? 'Unknown'),
            'poster'      => $meta['poster'] ?: toAbsoluteUrl($pd2Data['poster'] ?? null, $baseUrl),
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

    echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error'   => 'Server error: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
