<?php
declare(strict_types=1);
// Freaky Weer – one P2000 module, adjustable area and fixed Wijkcentrum profile.
const SOURCE_BASE = 'https://p2000.network/api/';
const CACHE_SECONDS = 30;
const MAX_AGE_SECONDS = 3600;
const STALE_LIMIT_SECONDS = 300;
const EARTH_KM = 6371.0088;
const DEFAULT_LAT = 51.919;
const DEFAULT_LON = 4.399;

function cityName($value): ?string {
    if (!is_string($value)) return null;
    $value = trim($value);
    return preg_match("/^[\p{L}][\p{L}\p{M} .'\x{2019}-]{0,69}$/u", $value) === 1 ? $value : null;
}

function coordinate($value, float $min, float $max): ?float {
    if ((!is_string($value) && !is_int($value) && !is_float($value)) || !is_numeric($value)) return null;
    $n = (float)$value;
    return is_finite($n) && $n >= $min && $n <= $max ? $n : null;
}

function selection(array $query): ?array {
    // This profile deliberately ignores arbitrary coordinates, city and radius.
    if (($query['profile'] ?? '') === 'wijkcentrum') return ['mode'=>'city','city'=>'Schiedam','fixed'=>true];
    $mode = $query['scope'] ?? (isset($query['lat'],$query['lon']) ? 'radius' : 'city');
    if ($mode === 'city') {
        $city = cityName($query['city'] ?? 'Schiedam');
        return $city ? ['mode'=>'city','city'=>$city,'fixed'=>false] : null;
    }
    if ($mode !== 'radius') return null;
    $lat = coordinate($query['lat'] ?? DEFAULT_LAT, 50.5, 54.0);
    $lon = coordinate($query['lon'] ?? DEFAULT_LON, 3.0, 7.5);
    $radius = filter_var($query['radius'] ?? 5, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1,'max_range'=>25]]);
    if ($lat === null || $lon === null || $radius === false) return null;
    // Use approximate place centres, not precise address coordinates.
    return ['mode'=>'radius','lat'=>round($lat,3),'lon'=>round($lon,3),'radius'=>$radius,'fixed'=>false];
}

function distanceKm(float $lat1, float $lon1, float $lat2, float $lon2): float {
    $dLat=deg2rad($lat2-$lat1);
    $dLon=deg2rad($lon2-$lon1);
    $a=sin($dLat/2)**2 + cos(deg2rad($lat1))*cos(deg2rad($lat2))*sin($dLon/2)**2;
    return 2*EARTH_KM*asin(sqrt(max(0,min(1,$a))));
}

function sourceUrl(array $area): string {
    if ($area['mode'] === 'city') return SOURCE_BASE . 'p2000-messages?' . http_build_query(['filter'=>['city'=>$area['city']],'per_page'=>100]);
    $angle=$area['radius']/EARTH_KM;
    $dLat=rad2deg($angle);
    $dLon=rad2deg(asin(min(1,sin($angle)/cos(deg2rad($area['lat'])))));
    // A generous bounding box, followed by exact circular filtering.
    return SOURCE_BASE . 'map?' . http_build_query([
        'south'=>$area['lat']-$dLat-0.00005,'north'=>$area['lat']+$dLat+0.00005,
        'west'=>$area['lon']-$dLon-0.00005,'east'=>$area['lon']+$dLon+0.00005,
        'filter'=>['time'=>1]
    ]);
}

function cityMatches(array $row, string $city): bool {
    $reported = $row['city'] ?? null;
    if (is_string($reported)) return preg_match('/^'.preg_quote($city,'/').'$/iu',trim($reported)) === 1;
    // The verified city-feed response has no city field; require explicit destination confirmation.
    $readable = $row['readable_message'] ?? '';
    return is_string($readable) && preg_match('/\b(?:in|te|naar)\s+'.preg_quote($city,'/').'[.!]?\s*$/iu', $readable) === 1;
}

function areaMatch(array $row, array $area): ?array {
    if ($area['mode'] === 'city') return cityMatches($row,$area['city']) ? ['city'=>$area['city']] : null;
    $lat = coordinate($row['latitude'] ?? null, -90, 90);
    $lon = coordinate($row['longitude'] ?? null, -180, 180);
    if ($lat === null || $lon === null) return null;
    $km = distanceKm($area['lat'],$area['lon'],$lat,$lon);
    if ($km > $area['radius']) return null;
    return ['distanceKm'=>round($km,1)];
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

function normaliseMessages(array $rows, int $now, ?array $area=null): array {
    $area = $area ?? selection(['profile'=>'wijkcentrum']);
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
        if (!is_array($row)) continue;
        $match=areaMatch($row,$area);
        if ($match === null) continue;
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
        $priority = is_scalar($row['priority'] ?? null) ? (string)$row['priority'] : '';
        $items[] = [
            'id' => $id,
            'time' => $date->format(DATE_ATOM),
            'discipline' => $discipline,
            'category' => safeCategory($discipline, $text),
            'priority' => $priority === '1' ? 'Spoed' : ($priority === '2' ? 'Gepaste spoed' : 'Melding')
        ] + $match;
        if (count($items) >= 12) break;
    }
    return $items;
}

function upstream(array $area): ?array {
    $url=sourceUrl($area);
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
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
        $raw = @file_get_contents($url, false, stream_context_create(['http' => [
            'timeout' => 8, 'follow_location' => 0,
            'header' => "Accept: application/json\r\nUser-Agent: FreakyWeer/Schiedam-P2000\r\n"
        ]]));
        if (!is_string($raw)) return null;
    }
    if (strlen($raw) > 2000000) return null;
    $response = json_decode($raw, true);
    return is_array($response) && isset($response['data']) && is_array($response['data']) ? ['rows'=>$response['data'],'partial'=>($response['truncated'] ?? false) === true] : null;
}

function currentFeed(array $area): array {
    $cache = sys_get_temp_dir() . '/freaky-p2000-' . hash('sha256', __FILE__ . json_encode($area)) . '.json';
    $now = time();
    $previous = json_decode((string)@file_get_contents($cache), true);
    $valid = is_array($previous) && is_int($previous['fetchedAt'] ?? null) && is_array($previous['items'] ?? null);
    if ($valid && $now - $previous['fetchedAt'] >= 0 && $now - $previous['fetchedAt'] < CACHE_SECONDS)
        return ['status'=>!empty($previous['partial'])?'partial':'live','updatedAt'=>gmdate(DATE_ATOM,$previous['fetchedAt']),'items'=>$previous['items']];
    $reply = upstream($area);
    if ($reply !== null) {
        $items = normaliseMessages($reply['rows'], $now, $area);
        $tmp = @tempnam(sys_get_temp_dir(), 'freaky-p2000-');
        if (is_string($tmp)) {
            @chmod($tmp, 0600);
            if (@file_put_contents($tmp, json_encode(['fetchedAt'=>$now,'items'=>$items,'partial'=>$reply['partial']])) !== false) @rename($tmp, $cache);
            if (is_file($tmp)) @unlink($tmp);
        }
        return ['status'=>$reply['partial']?'partial':'live','updatedAt'=>gmdate(DATE_ATOM,$now),'items'=>$items];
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
    $fixed = selection(['profile'=>'wijkcentrum','scope'=>'radius','city'=>'Rotterdam','radius'=>25,'lat'=>52,'lon'=>5]);
    $circle=selection(['scope'=>'radius','lat'=>51.919,'lon'=>4.399,'radius'=>5]);
    $circleRows=[array_replace($base,['id'=>11,'latitude'=>51.929,'longitude'=>4.409]),array_replace($base,['id'=>12,'latitude'=>51.959,'longitude'=>4.459]),array_replace($base,['id'=>13,'latitude'=>51.999,'longitude'=>4.399]),array_replace($base,['id'=>14,'latitude'=>null,'longitude'=>null])];
    $circleResult=normaliseMessages($circleRows,$now,$circle);
    $ok = $ok && $fixed===['mode'=>'city','city'=>'Schiedam','fixed'=>true] && array_column($circleResult,'id')===['11'] && $circleResult[0]['distanceKm']<5 && !isset($circleResult[0]['latitude']) && selection(['scope'=>'radius','radius'=>26])===null && selection(['scope'=>'radius','lat'=>91])===null;
    echo $ok ? "PASS: fixed profile, city and exact circle, deduplication, expiry, priority, privacy.\n" : "FAIL\n";
    exit($ok ? 0 : 1);
}
if (isset($_GET['format']) && $_GET['format'] === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $area=selection($_GET);
    if ($area === null) {http_response_code(400);echo json_encode(['status'=>'unavailable','updatedAt'=>null,'items'=>[]]);exit;}
    $feed = currentFeed($area);
    echo json_encode($feed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
?><!doctype html>
<html lang="nl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="theme-color" content="#10273f">
<title>Freaky Weer – P2000</title>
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

[hidden]{display:none!important}.filters{display:flex;align-items:end;gap:12px;flex-wrap:wrap;background:#ffffff09;border:1px solid var(--line);border-radius:14px;padding:13px 15px;margin-top:18px}.filters label{display:flex;flex-direction:column;gap:6px;color:var(--dim);font-size:14px}.filters select{font:inherit;color:var(--ink);background:var(--panel);border:1px solid var(--line);padding:10px;border-radius:10px}.filters input[type=range]{accent-color:var(--gold);width:170px}.filters output{color:var(--gold);font-weight:700}.filter-help{max-width:310px;font-size:13px;color:var(--dim);padding:4px 0}.distance{color:var(--dim);font-size:13px;margin-top:5px}.tv .filters{display:none}.tv #profile-note{font-size:15px}
</style>
</head>
<body>
<main>
<header><div><div class="brand">Freaky Weer</div><h1 id="heading">P2000</h1></div><div class="controls"><a class="back" href="/">Terug naar het weer</a><button type="button" id="tv">TV-modus</button></div></header>
<form id="filters" class="filters" hidden><label>Locatie<select id="place"></select></label><label>Gebied<select id="scope"><option value="city">Alleen plaats</option><option value="radius">Cirkel rond locatie</option></select></label><label id="radius-field">Straal <output id="radius-label">5 km</output><input id="radius" type="range" min="1" max="25" step="1" value="5"></label><div class="filter-help">Andere locatie? Kies die in Freaky Weer en open P2000 opnieuw. De cirkel gebruikt geocodeerde meldingen.</div></form>
<div class="clock"><div><div id="clock" aria-label="Lokale tijd">--:--</div><div id="date"></div></div><div id="status" role="status">Verbinding maken…</div></div>
<section aria-label="Lokale P2000-meldingen"><div class="list-head"><h2>Laatste meldingen</h2><span class="period">Afgelopen uur</span></div><div id="messages"><div class="empty">Meldingen ophalen…</div></div></section>
<footer><span><span id="profile-note">Geen adressen of medische details</span></span><span>Bron: <a href="https://p2000.network/" rel="noopener noreferrer" target="_blank">P2000 Network</a> · Indicatief, geen officieel alarmsysteem</span></footer>
</main>
<script>
'use strict';
const byId=id=>document.getElementById(id);
const clock=new Intl.DateTimeFormat('nl-NL',{timeZone:'Europe/Amsterdam',hour:'2-digit',minute:'2-digit',second:'2-digit'});
const day=new Intl.DateTimeFormat('nl-NL',{timeZone:'Europe/Amsterdam',weekday:'long',day:'numeric',month:'long',year:'numeric'});
const shortTime=new Intl.DateTimeFormat('nl-NL',{timeZone:'Europe/Amsterdam',hour:'2-digit',minute:'2-digit'});
function tick(){const now=new Date();byId('clock').textContent=clock.format(now);byId('date').textContent=day.format(now);}
tick();setInterval(tick,1000);
const messages=byId('messages'),status=byId('status'),tv=byId('tv');
const params=new URLSearchParams(location.search);
const fixed=params.get('profile')==='wijkcentrum';
const presets=[
 {label:'Schiedam',city:'Schiedam',lat:51.919,lon:4.399},
 {label:'Rotterdam',city:'Rotterdam',lat:51.924,lon:4.478},
 {label:'Vlaardingen',city:'Vlaardingen',lat:51.912,lon:4.342},
 {label:'Hoek van Holland',city:'Hoek van Holland',lat:51.978,lon:4.128},
 {label:'Herwijnen',city:'Herwijnen',lat:51.826,lon:5.129}
];
function cityValue(v){return typeof v==='string'&&/^[\p{L}][\p{L}\p{M} .'\u2019-]{0,69}$/u.test(v.trim())?v.trim():null;}
function coordinates(lat,lon){return Number.isFinite(lat)&&Number.isFinite(lon)&&lat>=50.5&&lat<=54&&lon>=3&&lon<=7.5;}
const places=presets.slice();
let place=presets[0];
if(!fixed){
 const city=cityValue(params.get('city'));
 const hasCenter=params.has('lat')&&params.has('lon')&&coordinates(Number(params.get('lat')),Number(params.get('lon')));
 const name=cityValue(params.get('name'))||city||'Gekozen locatie';
 if(hasCenter){
  const lat=Number(Number(params.get('lat')).toFixed(3)),lon=Number(Number(params.get('lon')).toFixed(3));
  place=presets.find(p=>p.lat===lat&&p.lon===lon&&(name===p.label||name==='Gekozen locatie'))||{label:name,city,lat,lon};
  if(!places.includes(place))places.push(place);
 }else if(city){
  place=presets.find(p=>p.city.toLowerCase()===city.toLowerCase())||{label:city,city,lat:null,lon:null};
  if(!places.includes(place))places.push(place);
 }
}
let mode=fixed?'city':(params.get('scope')==='radius'||(!params.has('scope')&&params.has('lat'))?'radius':'city');
if(!place.city)mode='radius';
if(!coordinates(place.lat,place.lon))mode='city';
const initialRadius=Number(params.get('radius'));
let radius=Number.isInteger(initialRadius)&&initialRadius>=1&&initialRadius<=25?initialRadius:5;
function element(tag,cls,text){const node=document.createElement(tag);node.className=cls;node.textContent=text;return node;}
function empty(text){messages.replaceChildren(element('div','empty',text));}
function statusText(state,text){status.dataset.status=state;status.textContent=text;}
function initTV(){const enabled=params.get('tv')==='1'||fixed;document.body.classList.toggle('tv',enabled);tv.textContent=enabled?'TV-modus afsluiten':'TV-modus';}
initTV();tv.addEventListener('click',()=>{const active=document.body.classList.toggle('tv');tv.textContent=active?'TV-modus afsluiten':'TV-modus';if(!fixed){const url=new URL(location.href);if(active)url.searchParams.set('tv','1');else url.searchParams.delete('tv');history.replaceState(null,'',url);}if(active&&document.documentElement.requestFullscreen)document.documentElement.requestFullscreen().catch(()=>{});else if(!active&&document.fullscreenElement)document.exitFullscreen().catch(()=>{});});
function syncControls(){
 byId('heading').textContent=fixed?'P2000 Schiedam':(mode==='city'?'P2000 '+place.city:'P2000 · '+place.label);
 byId('profile-note').textContent=fixed?'Wijkcentrum · Uitsluitend Schiedam · Geen adressen of medische details':(mode==='city'?'Uitsluitend '+place.city:'Binnen '+radius+' km van '+place.label)+' · Geen adressen of medische details';
 if(fixed)return;
 byId('scope').value=mode;
 byId('scope').options[0].disabled=!place.city;
 byId('scope').options[1].disabled=!coordinates(place.lat,place.lon);
 byId('radius-field').hidden=mode!=='radius';
 byId('radius').value=String(radius);
 byId('radius-label').textContent=radius+' km';
}
function filterQuery(){
 const q=new URLSearchParams();
 if(fixed){q.set('profile','wijkcentrum');return q;}
 q.set('scope',mode);
 if(mode==='city')q.set('city',place.city);
 else{q.set('lat',place.lat.toFixed(3));q.set('lon',place.lon.toFixed(3));q.set('radius',String(radius));}
 return q;
}
let last=null,activeRequest=null,requestId=0;
function changed(){
 if(fixed)return;
 syncControls();
 const url=new URL(location.href),settings=filterQuery();
 if(mode==='city'&&coordinates(place.lat,place.lon)){settings.set('lat',place.lat.toFixed(3));settings.set('lon',place.lon.toFixed(3));}
 if(place.city)settings.set('city',place.city);
 if(place.label!=='Gekozen locatie')settings.set('name',place.label);
 if(document.body.classList.contains('tv'))settings.set('tv','1');
 url.search=settings.toString();history.replaceState(null,'',url);
 last=null;statusText('loading','Verbinding maken…');empty('Meldingen ophalen…');
 if(activeRequest)activeRequest.abort();
 activeRequest=null;refresh();
}
if(!fixed){
 byId('filters').hidden=false;
 places.forEach((p,i)=>{const o=element('option','',p.label);o.value=String(i);byId('place').append(o);});
 byId('place').value=String(places.indexOf(place));
 byId('filters').addEventListener('submit',e=>e.preventDefault());
 byId('place').addEventListener('change',()=>{place=places[Number(byId('place').value)]||presets[0];if(!place.city)mode='radius';if(!coordinates(place.lat,place.lon))mode='city';changed();});
 byId('scope').addEventListener('change',()=>{mode=byId('scope').value;changed();});
 byId('radius').addEventListener('input',()=>{byId('radius-label').textContent=byId('radius').value+' km';});
 byId('radius').addEventListener('change',()=>{radius=Number(byId('radius').value);changed();});
}
syncControls();
function itemInArea(item){
 if(mode==='radius'&&!fixed)return typeof item.distanceKm==='number'&&Number.isFinite(item.distanceKm)&&item.distanceKm>=0&&item.distanceKm<=radius;
 const desired=fixed?'Schiedam':place.city;
 return typeof item.city==='string'&&typeof desired==='string'&&item.city.toLocaleLowerCase('nl')===desired.toLocaleLowerCase('nl');
}
function show(feed){
 const updated=feed.updatedAt?new Date(feed.updatedAt):null;
 if(feed.status==='unavailable'||!updated||!Number.isFinite(updated.getTime())){statusText('unavailable','Bron tijdelijk niet bereikbaar');empty('Live meldingen tijdelijk niet beschikbaar.');return;}
 const fresh=feed.status==='live',partial=feed.status==='partial';
 statusText(fresh?'live':partial?'partial':'stale',(fresh?'Bijgewerkt ':partial?'Mogelijk onvolledig · ':'Vertraagd · laatst opgehaald ')+shortTime.format(updated));
 const list=Array.isArray(feed.items)?feed.items.filter(x=>x&&itemInArea(x)&&Number.isFinite(Date.parse(x.time))&&Date.now()-Date.parse(x.time)<=3600000&&Date.parse(x.time)<=Date.now()+60000):[];
 if(!list.length){empty(fresh?(fixed?'Geen Schiedamse meldingen in het afgelopen uur.':'Geen meldingen in dit gebied in het afgelopen uur.'):'Geen passende meldingen in de beschikbare gegevens.');return;}
 const fragment=document.createDocumentFragment();
 for(const x of list.slice(0,12)){
  const card=element('article','incident','');card.dataset.service=x.discipline;
  const left=element('div','','');left.append(element('div','service',x.discipline),element('div','category',x.category));
  if(!fixed&&mode==='radius')left.append(element('div','distance','Afstand tot gekozen locatie: ca. '+Math.round(x.distanceKm)+' km'));
  const right=element('div','','');right.append(element('div','time',shortTime.format(new Date(x.time))),element('div','priority',x.priority));
  card.append(left,right);fragment.append(card);
 }
 messages.replaceChildren(fragment);
}
async function refresh(){
 if(activeRequest)return;
 const ctrl=new AbortController(),id=++requestId;
 activeRequest=ctrl;
 const timeout=setTimeout(()=>ctrl.abort(),12000),q=filterQuery();q.set('format','json');
 try{
  const r=await fetch('?'+q.toString(),{cache:'no-store',signal:ctrl.signal});if(!r.ok)throw Error('HTTP');
  const feed=await r.json();if(!['live','partial','stale','unavailable'].includes(feed.status))throw Error('Invalid');
  if(id!==requestId)return;show(feed);last=feed;
 }catch(e){if(id!==requestId)return;if(last&&last.updatedAt&&Date.now()-Date.parse(last.updatedAt)<=300000){show({...last,status:'stale'});}else{statusText('unavailable','Verbinding verbroken');empty('Live meldingen tijdelijk niet beschikbaar.');}}
 finally{clearTimeout(timeout);if(id===requestId)activeRequest=null;}
}
refresh();setInterval(refresh,30000);document.addEventListener('visibilitychange',()=>{if(!document.hidden)refresh();});
</script>
</body>
</html>
