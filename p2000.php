<?php
declare(strict_types=1);
// Freaky Weer – P2000 Schiedam. Public display; no raw messages or coordinates.
const SOURCE_URL = 'https://p2000.network/api/p2000-messages?filter%5Bcity%5D=Schiedam&per_page=100';
const CACHE_SECONDS = 30;
const MAX_AGE_SECONDS = 3600;
const STALE_LIMIT_SECONDS = 300;

function schiedamOnly(array $row): bool {
    // The source request already uses an exact geocoded city filter.
    // The observed response lacks a city field; require independent explicit confirmation.
    $city = $row['city'] ?? null;
    if (is_string($city)) return strcasecmp(trim($city), 'Schiedam') === 0;
    $readable = $row['readable_message'] ?? '';
    return is_string($readable) && preg_match('/\b(?:in|te)\s+Schiedam[.!]?\s*$/iu', $readable) === 1;
}

function safeCategory(string $discipline, string $text): string {
    if ($discipline === 'Ambulance') return 'Ambulancemelding';
    if ($discipline === 'Politie') return 'Politiemelding';
    if ($discipline === 'Brandweer') {
        foreach ([
            'wateroverlast' => 'Wateroverlast',
            'stormschade' => 'Stormschade',
            'verkeersongeval' => 'Verkeersongeval',
            'assistentie ambulance' => 'Hulpverlening',
            'brand' => 'Brand / brandalarm',
            'hulpverlening' => 'Hulpverlening'
        ] as $word => $label) {
            // Search the descriptive part only, not the leading discipline name.
            $description = preg_replace('/^Brandweer\b\s*/iu', '', $text);
            if (preg_match('/\b' . preg_quote($word, '/') . '\b/iu', $description ?? '') === 1) return $label;
        }
        return 'Brandweermelding';
    }
    return 'Hulpverleningsmelding';
}

function normaliseMessages(array $rows, int $now): array {
    $items = [];
    $seenIds = [];
    $recent = [];
    $tz = new DateTimeZone('Europe/Amsterdam');
    usort($rows, static function ($a, $b): int {
        $at = is_array($a) && is_string($a['message_date'] ?? null) ? $a['message_date'] : '';
        $bt = is_array($b) && is_string($b['message_date'] ?? null) ? $b['message_date'] : '';
        return strcmp($bt, $at);
    });
    foreach ($rows as $row) {
        if (!is_array($row) || !schiedamOnly($row)) continue;
        $id = $row['id'] ?? null;
        if ((!is_int($id) && !is_string($id)) || !ctype_digit((string)$id)) continue;
        $id = (string)$id;
        if (isset($seenIds[$id])) continue;
        $dt = $row['message_date'] ?? null;
        if (!is_string($dt)) continue;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $dt, $tz);
        if (!$date || $date->format('Y-m-d H:i:s') !== $dt) continue;
        $ts = $date->getTimestamp();
        if ($ts > $now + 60 || $now - $ts > MAX_AGE_SECONDS) continue;
        $discipline = $row['discipline'] ?? null;
        if (!in_array($discipline, ['Brandweer','Ambulance','Politie'], true)) $discipline = 'Hulpverlening';
        $text = is_string($row['readable_message'] ?? null) ? $row['readable_message'] : '';
        $signature = hash('sha256', $discipline . '|' . strtolower(trim((string)preg_replace('/\s+/', ' ', $text))));
        if ($text !== '' && isset($recent[$signature]) && abs($recent[$signature] - $ts) <= 180) continue;
        $seenIds[$id] = true;
        if ($text !== '') $recent[$signature] = $ts;
        $priority = (string)($row['priority'] ?? '');
        $items[] = [
            'id' => $id,
            'time' => $date->format(DATE_ATOM),
            'city' => 'Schiedam',
            'discipline' => $discipline,
            'category' => safeCategory($discipline, $text),
            'priority' => $priority === '1' ? 'Spoed' : ($priority === '2' ? 'Gepaste spoed' : 'Melding')
        ];
        if (count($items) >= 12) break;
    }
    return $items;
}

function upstream(): ?array {
    if (function_exists('curl_init')) {
        $ch = curl_init(SOURCE_URL);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 8, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_USERAGENT => 'FreakyWeer/Schiedam-P2000'
        ]);
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($status !== 200 || !is_string($raw)) return null;
    } else {
        $raw = @file_get_contents(SOURCE_URL, false, stream_context_create(['http' => [
            'timeout' => 8, 'follow_location' => 0,
            'header' => "Accept: application/json\r\nUser-Agent: FreakyWeer/Schiedam-P2000\r\n"
        ]]));
        if (!is_string($raw)) return null;
    }
    if (strlen($raw) > 2000000) return null;
    $response = json_decode($raw, true);
    return is_array($response) && isset($response['data']) && is_array($response['data']) ? $response['data'] : null;
}

function currentFeed(): array {
    $cache = sys_get_temp_dir() . '/freaky-p2000-' . hash('sha256', __FILE__) . '.json';
    $now = time();
    $previous = json_decode((string)@file_get_contents($cache), true);
    $valid = is_array($previous) && is_int($previous['fetchedAt'] ?? null) && is_array($previous['items'] ?? null);
    if ($valid && $now - $previous['fetchedAt'] >= 0 && $now - $previous['fetchedAt'] < CACHE_SECONDS)
        return ['status'=>'live','updatedAt'=>gmdate(DATE_ATOM,$previous['fetchedAt']),'items'=>$previous['items']];
    $rows = upstream();
    if ($rows !== null) {
        $items = normaliseMessages($rows, $now);
        $tmp = @tempnam(sys_get_temp_dir(), 'freaky-p2000-');
        if (is_string($tmp)) {
            @chmod($tmp, 0600);
            if (@file_put_contents($tmp, json_encode(['fetchedAt'=>$now,'items'=>$items])) !== false) @rename($tmp, $cache);
            if (is_file($tmp)) @unlink($tmp);
        }
        return ['status'=>'live','updatedAt'=>gmdate(DATE_ATOM,$now),'items'=>$items];
    }
    if ($valid && $now - $previous['fetchedAt'] >= 0 && $now - $previous['fetchedAt'] <= STALE_LIMIT_SECONDS)
        return ['status'=>'stale','updatedAt'=>gmdate(DATE_ATOM,$previous['fetchedAt']),'items'=>array_values(array_filter($previous['items'], static function ($item) use ($now) {return isset($item['time']) && strtotime($item['time']) >= $now - MAX_AGE_SECONDS;}))];
    return ['status'=>'unavailable','updatedAt'=>null,'items'=>[]];
}

// A deterministic command-line test: php p2000.php --self-test
if (PHP_SAPI === 'cli' && in_array('--self-test', $argv ?? [], true)) {
    $now = (new DateTimeImmutable('2027-01-01 14:00:00', new DateTimeZone('Europe/Amsterdam')))->getTimestamp();
    $base = ['id'=>1,'readable_message'=>'Brandweer met spoed naar wateroverlast in Schiedam','message_date'=>'2027-01-01 13:55:00','discipline'=>'Brandweer','priority'=>'1'];
    $rows = [
        $base,
        array_replace($base, ['id'=>2,'message_date'=>'2027-01-01 13:54:00']),
        array_replace($base, ['id'=>3,'readable_message'=>'Brandweer uit Schiedam naar een melding in Rotterdam']),
        array_replace($base, ['id'=>4,'city'=>'Vlaardingen']),
        array_replace($base, ['id'=>5,'readable_message'=>'Onbekende bestemming']),
        array_replace($base, ['id'=>6,'message_date'=>'2027-01-01 12:00:00']),
        array_replace($base, ['id'=>7,'discipline'=>'Ambulance','readable_message'=>'Ambulance naar Voorbeeldstraat 99 in Schiedam','message_date'=>'2027-01-01 13:57:00','priority'=>'2']),
        array_replace($base, ['id'=>8,'city'=>'Schiedam','readable_message'=>'Brandweer met spoed naar stormschade','message_date'=>'2027-01-01 13:58:00']),
        array_replace($base, ['id'=>9,'message_date'=>'2027-01-01 14:10:00']),
    ];
    $result = normaliseMessages($rows, $now);
    $ids = array_column($result, 'id');
    $ok = $ids === ['8','7','1'] && $result[0]['category'] === 'Stormschade' && $result[1]['category'] === 'Ambulancemelding' && $result[2]['category'] === 'Wateroverlast' && strpos(json_encode($result), 'Voorbeeldstraat') === false;
    echo $ok ? "PASS: locality, deduplication, expiry, priority, privacy.\n" : "FAIL\n";
    exit($ok ? 0 : 1);
}
if (isset($_GET['format']) && $_GET['format'] === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $feed = currentFeed();
    echo json_encode($feed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
?><!doctype html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#10273f">
<title>Freaky Weer – P2000 Schiedam</title>
<style>
:root{color-scheme:dark;--bg:#10273f;--panel:#1a3b50;--ink:#f5fbff;--dim:#b5cddb;--gold:#ffdf85;--line:#ffffff26}
*{box-sizing:border-box}body{margin:0;background:linear-gradient(140deg,#10273f,#24566d);color:var(--ink);font:16px/1.5 system-ui,sans-serif;min-height:100vh}
main{width:min(1120px,100%);margin:auto;padding:clamp(16px,3vw,42px)}
header{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;border-bottom:1px solid var(--line);padding-bottom:18px}
h1{font-size:clamp(25px,4vw,47px);line-height:1.1;margin:4px 0}.brand{color:var(--gold);font-size:14px;font-weight:700;letter-spacing:.04em}
a{color:inherit}button{border:1px solid var(--line);background:#ffffff14;color:var(--ink);font:inherit;padding:10px 16px;border-radius:12px;cursor:pointer}
button:focus-visible,a:focus-visible{outline:2px solid var(--gold);outline-offset:3px}
.controls{display:flex;gap:12px;align-items:center;flex-wrap:wrap}.back{font-size:14px;color:var(--dim)}
.clock{padding:28px 0 24px;display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap}
#clock{font-variant-numeric:tabular-nums;font-size:clamp(48px,9vw,100px);font-weight:750;line-height:1;letter-spacing:-.05em}#date{margin-top:7px;color:var(--dim);font-size:clamp(16px,2.1vw,23px)}
#status{font-size:16px;color:var(--dim);display:flex;align-items:center;gap:8px}#status:before{content:'';display:block;width:10px;height:10px;border-radius:50%;background:#c9b075}#status[data-status=live]:before{background:#77d6a5}
.list-head{display:flex;justify-content:space-between;align-items:center;gap:12px;margin:6px 0 14px}h2{font-size:clamp(21px,2.5vw,29px);margin:0}.period{color:var(--dim)}
#messages{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}
.incident{border:1px solid var(--line);border-left:5px solid #9db5ca;border-radius:14px;background:#ffffff09;display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px;padding:17px 19px;min-height:108px;align-items:center}
.incident[data-service=Brandweer]{border-left-color:#ff8c82}.incident[data-service=Ambulance]{border-left-color:#f6d478}.incident[data-service=Politie]{border-left-color:#8ec7ff}
.service{font-weight:700;font-size:15px;color:var(--dim)}.category{font-size:clamp(19px,2.3vw,27px);font-weight:750;line-height:1.25}.time{font-size:clamp(18px,2vw,24px);font-variant-numeric:tabular-nums;font-weight:700}.priority{font-size:13px;color:var(--dim);text-align:right}
.empty{grid-column:1/-1;color:var(--dim);text-align:center;padding:clamp(38px,8vw,95px) 20px;border:1px dashed var(--line);border-radius:18px;font-size:clamp(18px,2.2vw,27px)}
footer{border-top:1px solid var(--line);margin-top:24px;padding-top:14px;color:var(--dim);font-size:14px;display:flex;gap:12px;justify-content:space-between;flex-wrap:wrap}
body.tv main{width:100%;max-width:1800px}.tv .controls .back{display:none}.tv #messages{grid-template-columns:repeat(3,minmax(0,1fr))}.tv .clock{padding:18px 0}.tv .incident{min-height:115px}
@media(max-width:850px){.tv #messages{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:560px){#messages,.tv #messages{grid-template-columns:1fr}.clock{align-items:flex-start}.incident{min-height:94px}}
</style>
</head>
<body>
<main>
<header><div><div class="brand">Freaky Weer</div><h1>P2000 Schiedam</h1></div><div class="controls"><a class="back" href="/">Terug naar het weer</a><button type="button" id="tv">TV-modus</button></div></header>
<div class="clock"><div><div id="clock" aria-label="Lokale tijd">--:--</div><div id="date"></div></div><div id="status" role="status">Verbinding maken…</div></div>
<section aria-label="Schiedamse P2000-meldingen"><div class="list-head"><h2>Laatste meldingen</h2><span class="period">Afgelopen uur</span></div><div id="messages"><div class="empty">Meldingen ophalen…</div></div></section>
<footer><span>Uitsluitend Schiedam · Geen adressen of medische details</span><span>Bron: <a href="https://p2000.network/" rel="noopener noreferrer" target="_blank">P2000 Network</a> · Indicatief, geen officieel alarmsysteem</span></footer>
</main>
<script>
'use strict';
const byId=id=>document.getElementById(id);
const clock = new Intl.DateTimeFormat('nl-NL',{timeZone:'Europe/Amsterdam',hour:'2-digit',minute:'2-digit',second:'2-digit'});
const day = new Intl.DateTimeFormat('nl-NL',{timeZone:'Europe/Amsterdam',weekday:'long',day:'numeric',month:'long',year:'numeric'});
const shortTime = new Intl.DateTimeFormat('nl-NL',{timeZone:'Europe/Amsterdam',hour:'2-digit',minute:'2-digit'});
function tick(){const now=new Date();byId('clock').textContent=clock.format(now);byId('date').textContent=day.format(now);}
tick();setInterval(tick,1000);
const messages=byId('messages'),status=byId('status'),tv=byId('tv');
function element(tag,cls,text){const node=document.createElement(tag);node.className=cls;node.textContent=text;return node;}
function empty(text){messages.replaceChildren(element('div','empty',text));}
function statusText(state,text){status.dataset.status=state;status.textContent=text;}
function initTV(){const enabled=new URLSearchParams(location.search).get('tv')==='1';document.body.classList.toggle('tv',enabled);tv.textContent=enabled?'TV-modus afsluiten':'TV-modus';}
initTV();tv.addEventListener('click',()=>{const active=document.body.classList.toggle('tv');tv.textContent=active?'TV-modus afsluiten':'TV-modus';const url=new URL(location.href);if(active)url.searchParams.set('tv','1');else url.searchParams.delete('tv');history.replaceState(null,'',url);if(active&&document.documentElement.requestFullscreen)document.documentElement.requestFullscreen().catch(()=>{});else if(!active&&document.fullscreenElement)document.exitFullscreen().catch(()=>{});});
function show(feed){
 const updated=feed.updatedAt?new Date(feed.updatedAt):null;
 if(feed.status==='unavailable'||!updated||!Number.isFinite(updated.getTime())){statusText('unavailable','Bron tijdelijk niet bereikbaar');empty('Live meldingen tijdelijk niet beschikbaar.');return;}
 const fresh=feed.status==='live';
 statusText(fresh?'live':'stale',(fresh?'Bijgewerkt ':'Vertraagd · laatst opgehaald ')+shortTime.format(updated));
 const list=Array.isArray(feed.items)?feed.items.filter(x=>x&&x.city==='Schiedam'&&Number.isFinite(Date.parse(x.time))&&Date.now()-Date.parse(x.time)<=3600000&&Date.parse(x.time)<=Date.now()+60000):[];
 if(!list.length){empty(fresh?'Geen Schiedamse meldingen in het afgelopen uur.':'Geen recente meldingen uit de laatst opgehaalde gegevens.');return;}
 const fragment=document.createDocumentFragment();
 for(const x of list.slice(0,12)){
  const card=element('article','incident','');card.dataset.service=x.discipline;
  const left=element('div','','');left.append(element('div','service',x.discipline),element('div','category',x.category));
  const right=element('div','','');right.append(element('div','time',shortTime.format(new Date(x.time))),element('div','priority',x.priority));
  card.append(left,right);fragment.append(card);
 }
 messages.replaceChildren(fragment);
}
let last=null,pending=false;
async function refresh(){if(pending)return;pending=true;const ctrl=new AbortController();const timeout=setTimeout(()=>ctrl.abort(),12000);try{const r=await fetch('?format=json',{cache:'no-store',signal:ctrl.signal});if(!r.ok)throw Error('HTTP');const feed=await r.json();if(!['live','stale','unavailable'].includes(feed.status))throw Error('Invalid');show(feed);last=feed;}catch(e){if(last&&last.updatedAt&&Date.now()-Date.parse(last.updatedAt)<=300000){show({...last,status:'stale'});}else{statusText('unavailable','Verbinding verbroken');empty('Live meldingen tijdelijk niet beschikbaar.');}}finally{clearTimeout(timeout);pending=false;}}
refresh();setInterval(refresh,30000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});
</script>
</body>
</html>
