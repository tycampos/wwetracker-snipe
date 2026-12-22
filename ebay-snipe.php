<?php
// ============================================================
// ebay-snipe.php — eBay Bid Snipe Engine (runs on GitHub Actions, NOT Namecheap)
//
// Run:  php ebay-snipe.php
// Config comes from environment variables (set as GitHub secrets/vars):
//   SUPABASE_SERVICE_KEY  (secret)  Supabase service role key
//   EBAY_CERT_ID          (secret)  eBay production Cert ID (client secret)
//   EBAY_DRY_RUN          'true' (default) = log only, NEVER place a real bid. Set 'false' to go live.
//   EBAY_SANDBOX          'false' (default) = production
//   LOOK_AHEAD_SECONDS    default 1200  (start watching a bid this long before it fires)
//   MAX_RUN_SECONDS       default 1500  (one run lasts at most 25 min; the next cron run takes over)
// ============================================================

date_default_timezone_set('UTC');
set_time_limit(0);

function cfg(string $key, string $default): string {
    $v = getenv($key);
    return ($v !== false && $v !== '') ? $v : $default;
}

// ── CONFIG ───────────────────────────────────────────────────
define('EBAY_SANDBOX',  strtolower(cfg('EBAY_SANDBOX', 'false')) === 'true');
define('EBAY_DRY_RUN',  strtolower(cfg('EBAY_DRY_RUN', 'true'))  !== 'false');   // anything but 'false' = dry run
define('EBAY_APP_ID',   EBAY_SANDBOX ? 'TylerCam-wwetrack-SBX-a017de36f-d2a2c897' : 'TylerCam-wwetrack-PRD-c0abd8264-7dc72904');
define('EBAY_CERT_ID',  cfg('EBAY_CERT_ID', 'FIXEBAYCERT'));
define('EBAY_API_BASE', EBAY_SANDBOX ? 'https://api.sandbox.ebay.com' : 'https://api.ebay.com');

define('SUPABASE_URL',         'https://wvuvwcdumigqmenmvbic.supabase.co');
define('SUPABASE_SERVICE_KEY', cfg('SUPABASE_SERVICE_KEY', 'FIXSERVICEKEY'));

define('LOOK_AHEAD_SECONDS', (int)cfg('LOOK_AHEAD_SECONDS', '1200'));
define('MAX_RUN_SECONDS',    (int)cfg('MAX_RUN_SECONDS', '1500'));

// ── LOGGING (stdout → GitHub Actions log) ────────────────────
function logMsg(string $msg): void {
    echo '[' . date('Y-m-d H:i:s') . ' UTC] ' . $msg . PHP_EOL;
}

// ── HELPERS ──────────────────────────────────────────────────
function supabaseGet(string $path, array $params = []): ?array {
    $url = SUPABASE_URL . '/rest/v1/' . $path;
    if ($params) $url .= '?' . http_build_query($params);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'apikey: ' . SUPABASE_SERVICE_KEY,
            'Authorization: Bearer ' . SUPABASE_SERVICE_KEY,
            'Content-Type: application/json',
        ],
    ]);
    $res  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200) { logMsg("Supabase GET {$path} failed: HTTP {$code}"); return null; }
    return json_decode($res, true) ?? [];
}

function supabasePatch(string $path, string $filter, array $data): bool {
    $ch = curl_init(SUPABASE_URL . '/rest/v1/' . $path . '?' . $filter);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_CUSTOMREQUEST  => 'PATCH',
        CURLOPT_POSTFIELDS     => json_encode($data),
        CURLOPT_HTTPHEADER     => [
            'apikey: ' . SUPABASE_SERVICE_KEY,
            'Authorization: Bearer ' . SUPABASE_SERVICE_KEY,
            'Content-Type: application/json',
            'Prefer: return=minimal',
        ],
    ]);
    curl_exec($ch);                                   // exec FIRST, then read the status
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    $ok = $code >= 200 && $code < 300;
    if (!$ok) logMsg("Supabase PATCH {$path}?{$filter} failed: HTTP {$code}");
    return $ok;
}

function updateBid(string $id, array $data): void {
    $data['updated_at'] = date('c');
    supabasePatch('ebay_bids', 'id=eq.' . $id, $data);
}

function getEbayUserToken(string $userId): ?string {
    $rows = supabaseGet('ebay_connections', [
        'select'  => 'access_token,refresh_token,token_expires_at',
        'user_id' => 'eq.' . $userId,
        'limit'   => '1',
    ]);
    if (empty($rows[0])) return null;

    $conn      = $rows[0];
    $expiresAt = strtotime($conn['token_expires_at'] ?? '0');

    // Refresh if expiring within 5 minutes
    if ($expiresAt - time() < 300 && !empty($conn['refresh_token'])) {
        return refreshEbayToken($conn['refresh_token'], $userId);
    }
    return $conn['access_token'] ?? null;
}

function refreshEbayToken(string $refreshToken, string $userId): ?string {
    $credentials = base64_encode(EBAY_APP_ID . ':' . EBAY_CERT_ID);
    $ch = curl_init(EBAY_API_BASE . '/identity/v1/oauth2/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refreshToken,
            'scope'         => 'https://api.ebay.com/oauth/api_scope/buy.offer.auction',
        ]),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Basic ' . $credentials,
        ],
    ]);
    $res  = json_decode(curl_exec($ch), true);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($code !== 200 || empty($res['access_token'])) {
        logMsg("Token refresh failed for user {$userId}: HTTP {$code} " . json_encode($res));
        return null;
    }

    supabasePatch('ebay_connections', 'user_id=eq.' . $userId, [
        'access_token'     => $res['access_token'],
        'token_expires_at' => date('c', time() + ($res['expires_in'] ?? 7200)),
        'updated_at'       => date('c'),
    ]);
    return $res['access_token'];
}

function placeProxyBid(string $itemId, float $maxBid, string $userToken): array {
    $ch = curl_init(EBAY_API_BASE . '/buy/offer/v1_beta/bidding/' . $itemId . '/place_proxy_bid');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode([
            'maxAmount' => ['value' => number_format($maxBid, 2, '.', ''), 'currency' => 'USD'],
        ]),
        CURLOPT_HTTPHEADER => [
            'Authorization: Bearer ' . $userToken,
            'X-EBAY-C-MARKETPLACE-ID: EBAY_US',
            'Content-Type: application/json',
        ],
    ]);
    $res  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'body' => json_decode($res, true) ?? []];
}

// ── LISTING LOOKUP (fills in end time / title for bids saved without them) ──
function ebayAppToken(): ?string {
    static $tok = null, $exp = 0;
    if ($tok && $exp > time() + 60) return $tok;
    $ch = curl_init(EBAY_API_BASE . '/identity/v1/oauth2/token');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => http_build_query([
            'grant_type' => 'client_credentials',
            'scope'      => 'https://api.ebay.com/oauth/api_scope',
        ]),
        CURLOPT_HTTPHEADER => [
            'Content-Type: application/x-www-form-urlencoded',
            'Authorization: Basic ' . base64_encode(EBAY_APP_ID . ':' . EBAY_CERT_ID),
        ],
    ]);
    $res  = json_decode((string)curl_exec($ch), true);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($code !== 200 || empty($res['access_token'])) { logMsg("App token failed: HTTP {$code}"); return null; }
    $tok = $res['access_token'];
    $exp = time() + (int)($res['expires_in'] ?? 7200);
    return $tok;
}

function fetchListing(string $itemId): array {
    $token = ebayAppToken();
    if (!$token) return ['code' => 0, 'item' => []];
    $ch = curl_init(EBAY_API_BASE . '/buy/browse/v1/item/get_item_by_legacy_id?legacy_item_id=' . $itemId);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'X-EBAY-C-MARKETPLACE-ID: EBAY_US'],
    ]);
    $res  = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['code' => $code, 'item' => json_decode((string)$res, true) ?? []];
}

// ── PREFLIGHT ────────────────────────────────────────────────
if (SUPABASE_SERVICE_KEY === 'FIXSERVICEKEY' || EBAY_CERT_ID === 'FIXEBAYCERT') {
    logMsg('ABORT: SUPABASE_SERVICE_KEY and/or EBAY_CERT_ID not set (add them as GitHub secrets).');
    exit(1);
}

logMsg('Snipe engine started — ' . (EBAY_SANDBOX ? 'SANDBOX' : 'PRODUCTION') . ' — ' . (EBAY_DRY_RUN ? 'DRY RUN (no real bids)' : 'LIVE (real bids!)'));

// ── MAIN LOOP ────────────────────────────────────────────────
$deadline = time() + MAX_RUN_SECONDS;
$handled  = [];   // bid ids already processed in this run (never fire twice)
$lookupTried = [];   // bid id => last time we tried to look up its listing

while (time() < $deadline) {
    $bids = supabaseGet('ebay_bids', [
        'select'        => '*',
        'status'        => 'in.(pending,active)',
        'item_end_time' => 'not.is.null',
    ]);
    if ($bids === null) { sleep(10); continue; }   // Supabase hiccup — retry, don't fire blind

    // Bids saved without an end time (listing lookup failed in the browser): look them up here.
    $missing = supabaseGet('ebay_bids', [
        'select'        => 'id,ebay_item_id,item_title',
        'status'        => 'in.(pending,active)',
        'item_end_time' => 'is.null',
    ]);
    foreach ($missing ?? [] as $m) {
        $mid = $m['id'];
        if (isset($lookupTried[$mid]) && time() - $lookupTried[$mid] < 120) continue;   // don't hammer eBay
        $lookupTried[$mid] = time();
        $r = fetchListing($m['ebay_item_id']);
        if ($r['code'] === 200 && !empty($r['item']['itemEndDate'])) {
            if (!in_array('AUCTION', $r['item']['buyingOptions'] ?? [], true)) {
                updateBid($mid, ['status' => 'failed', 'bid_result' => 'Not an auction (Buy It Now only) — nothing to snipe']);
                logMsg("Bid {$mid} — item {$m['ebay_item_id']} is not an auction, marked failed");
            } else {
                updateBid($mid, ['item_end_time' => $r['item']['itemEndDate'], 'item_title' => $m['item_title'] ?: ($r['item']['title'] ?? null)]);
                logMsg("Bid {$mid} — found end time {$r['item']['itemEndDate']}");
                $bids = supabaseGet('ebay_bids', ['select' => '*', 'status' => 'in.(pending,active)', 'item_end_time' => 'not.is.null']) ?? $bids;
            }
        } elseif ($r['code'] === 404) {
            updateBid($mid, ['status' => 'failed', 'bid_result' => 'Listing not found or already ended']);
            logMsg("Bid {$mid} — listing {$m['ebay_item_id']} not found, marked failed");
        } else {
            logMsg("Bid {$mid} — listing lookup failed (HTTP {$r['code']}), will retry");
        }
    }

    $now = time();
    $due = [];

    foreach ($bids as $bid) {
        $id = $bid['id'];
        if (isset($handled[$id])) continue;

        $end    = strtotime($bid['item_end_time']);
        $snipe  = max(1, (int)($bid['snipe_seconds'] ?? 5));
        $maxBid = (float)($bid['max_bid'] ?? 0);

        if (!$end) {
            updateBid($id, ['status' => 'failed', 'bid_result' => 'Invalid auction end time']);
            $handled[$id] = true; continue;
        }
        if ($maxBid <= 0) {
            updateBid($id, ['status' => 'failed', 'bid_result' => 'Invalid max bid amount']);
            $handled[$id] = true; continue;
        }
        if ($end <= $now) {
            updateBid($id, ['status' => 'failed', 'bid_result' => 'Auction ended before bid could be placed']);
            $handled[$id] = true; continue;
        }

        $fireAt = $end - $snipe;
        if ($fireAt - $now > LOOK_AHEAD_SECONDS) continue;   // not close enough yet

        // Fire time already passed but auction still open: bid now if >=2s remain
        if ($fireAt <= $now) {
            if ($end - $now < 2) {
                updateBid($id, ['status' => 'failed', 'bid_result' => 'Too close to auction end to place bid']);
                $handled[$id] = true; continue;
            }
            $fireAt = $now;
        }

        if ($bid['status'] === 'pending') {
            updateBid($id, ['status' => 'active']);
            logMsg("Bid {$id} — now active, fires in " . ($fireAt - $now) . 's');
        }
        $due[] = ['bid' => $bid, 'fireAt' => $fireAt];
    }

    if (!$due) { logMsg('Nothing due within the look-ahead window — exiting'); break; }

    usort($due, fn($a, $b) => $a['fireAt'] <=> $b['fireAt']);
    $next   = $due[0];
    $bid    = $next['bid'];
    $id     = $bid['id'];
    $fireAt = $next['fireAt'];

    $wait = $fireAt - microtime(true);
    if ($wait > 20) {                       // far off: re-poll every 20s so new/cancelled bids are noticed
        sleep(20);
        continue;
    }
    if ($wait > 15) usleep((int)(($wait - 15) * 1e6));

    // ── Pre-warm (≈15s before fire): re-check the bid still stands, get a valid token ──
    $fresh = supabaseGet('ebay_bids', ['select' => 'status,max_bid', 'id' => 'eq.' . $id, 'limit' => '1']);
    if (empty($fresh[0]) || !in_array($fresh[0]['status'], ['pending', 'active'], true)) {
        logMsg("Bid {$id} — no longer pending/active (cancelled?), skipping");
        $handled[$id] = true; continue;
    }
    $maxBid = (float)$fresh[0]['max_bid'];

    $token = getEbayUserToken($bid['user_id']);
    if (!$token) {
        logMsg("Bid {$id} — no valid eBay token for user, marking failed");
        updateBid($id, ['status' => 'failed', 'bid_result' => 'No valid eBay account connected']);
        $handled[$id] = true; continue;
    }

    // ── Wait for the exact fire moment ──
    $remaining = $fireAt - microtime(true);
    if ($remaining > 0) usleep((int)($remaining * 1e6));

    $handled[$id] = true;   // mark BEFORE firing so it can never fire twice

    if (EBAY_DRY_RUN) {
        $msg = 'DRY RUN — would have bid $' . number_format($maxBid, 2) . ' on item ' . $bid['ebay_item_id'] . ' at ' . date('H:i:s') . ' UTC (no real bid placed)';
        logMsg("Bid {$id} — {$msg}. eBay token OK.");
        updateBid($id, ['status' => 'cancelled', 'bid_result' => $msg]);
        continue;
    }

    logMsg("Bid {$id} — FIRING \${$maxBid} on item {$bid['ebay_item_id']}");
    $result = placeProxyBid($bid['ebay_item_id'], $maxBid, $token);
    logMsg("Bid {$id} — eBay response: HTTP {$result['code']} " . json_encode($result['body']));

    if ($result['code'] === 200 || $result['code'] === 201) {
        $proxy  = $result['body']['proxyBidId'] ?? '';
        updateBid($id, ['status' => 'placed', 'bid_result' => 'Bid placed — max bid: $' . number_format($maxBid, 2) . ($proxy ? " (ref {$proxy})" : '')]);
        logMsg("Bid {$id} — SUCCESS");
    } else {
        $err = $result['body']['errors'][0]['message'] ?? $result['body']['message'] ?? 'Unknown error';
        updateBid($id, ['status' => 'failed', 'bid_result' => 'Failed: ' . $err]);
        logMsg("Bid {$id} — FAILED: {$err}");
    }
}

logMsg('Snipe engine finished');

