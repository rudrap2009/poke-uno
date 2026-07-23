<?php
if (file_exists(__DIR__ . '/log.php')) require_once __DIR__ . '/log.php';
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') exit(0);

$roomsDir = __DIR__ . '/rooms';
if (!is_dir($roomsDir)) @mkdir($roomsDir, 0777, true);

function getRoomPath($code) {
    global $roomsDir;
    return $roomsDir . '/' . preg_replace('/[^A-Z0-9]/', '', strtoupper($code)) . '.json';
}
function loadRoom($code) {
    $path = getRoomPath($code);
    return file_exists($path) ? json_decode(file_get_contents($path), true) : null;
}
function saveRoom($code, $roomData) {
    file_put_contents(getRoomPath($code), json_encode($roomData, JSON_PRETTY_PRINT), LOCK_EX);
}

function buildServerDeck() {
    $colors = ['Fire', 'Water', 'Grass', 'Lightning'];
    $deck = [];
    foreach ($colors as $color) {
        for ($i = 1; $i <= 9; $i++) {
            $deck[] = ['type' => 'number', 'color' => $color, 'value' => (string)$i, 'id' => $color . '_' . $i . '_a'];
            $deck[] = ['type' => 'number', 'color' => $color, 'value' => (string)$i, 'id' => $color . '_' . $i . '_b'];
        }
        foreach (['Skip', 'Reverse', '+2'] as $act) {
            $deck[] = ['type' => 'action', 'color' => $color, 'value' => $act, 'id' => $color . '_' . $act . '_a'];
            $deck[] = ['type' => 'action', 'color' => $color, 'value' => $act, 'id' => $color . '_' . $act . '_b'];
        }
    }
    for ($i = 0; $i < 4; $i++) {
        $deck[] = ['type' => 'wild', 'color' => 'Wild', 'value' => 'Wild', 'id' => 'wild_' . $i];
        $deck[] = ['type' => 'wild', 'color' => 'Wild', 'value' => 'Wild +4', 'id' => 'wild_4_' . $i];
    }
    shuffle($deck);
    return $deck;
}

if (isset($_GET['api']) || $_SERVER['REQUEST_METHOD'] === 'POST') {
    header("Content-Type: application/json");
    $raw = file_get_contents("php://input");
    $input = json_decode($raw, true) ?: [];
    $action = $_GET['api'] ?? ($input['action'] ?? '');

    if ($action === 'list_rooms') {
        $files = glob($roomsDir . '/*.json');
        $list = [];
        foreach ($files as $f) {
            $d = json_decode(file_get_contents($f), true);
            if ($d && ($d['is_public'] ?? true) && $d['status'] === 'waiting') {
                $list[] = ['room_code' => $d['room_code'], 'host_name' => $d['host_name'], 'player_count' => count($d['players']), 'max_players' => $d['max_players']];
            }
        }
        echo json_encode(['success' => true, 'rooms' => $list]);
        exit;
    }

    if ($action === 'create_room') {
        $code = substr(str_shuffle("ABCDEFGHJKLMNPQRSTUVWXYZ23456789"), 0, 5);
        $host = trim($input['host_name'] ?? 'Trainer 1');
        $max = intval($input['max_players'] ?? 4);
        $bots = intval($input['bot_count'] ?? 0);
        $players = [['id' => 'p_1', 'name' => $host, 'is_bot' => false, 'hand' => [], 'gotcha' => false]];
        $botNames = ["Brock-Bot", "Misty-Bot", "Gary-Bot"];
        for ($i = 0; $i < $bots && count($players) < $max; $i++) {
            $players[] = ['id' => 'bot_' . ($i + 1), 'name' => $botNames[$i], 'is_bot' => true, 'hand' => [], 'gotcha' => false];
        }
        $deck = buildServerDeck();
        $room = [
            'room_code' => $code, 'status' => (count($players) >= $max) ? 'playing' : 'waiting',
            'host_name' => $host, 'max_players' => $max, 'players' => $players, 'deck' => $deck,
            'discard_pile' => [], 'active_player_index' => 0, 'direction' => 1, 'pending_draw' => 0,
            'active_wild_type' => null, 'match_active' => false, 'winner' => null,
            'logs' => ["Lobby $code created."]
        ];
        if ($room['status'] === 'playing') {
            foreach ($room['players'] as &$p) { for ($k = 0; $k < 7; $k++) $p['hand'][] = array_pop($room['deck']); }
            $init = array_pop($room['deck']);
            while ($init['type'] === 'wild') { array_unshift($room['deck'], $init); $init = array_pop($room['deck']); }
            $room['discard_pile'][] = $init;
            $room['match_active'] = true;
        }
        saveRoom($code, $room);
        echo json_encode(['success' => true, 'room_code' => $code, 'player_id' => 'p_1']);
        exit;
    }

    if ($action === 'get_room') {
        $code = strtoupper(trim($_GET['code'] ?? ''));
        $room = loadRoom($code);
        if (!$room) { echo json_encode(['success' => false, 'message' => 'Room not found']); exit; }
        echo json_encode(['success' => true, 'room' => $room]);
        exit;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Poké-UNO</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Press+Start+2P&family=Inter:wght@400;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        body { font-family: 'Inter', sans-serif; background-color: #0b0f19; color: #f8fafc; }
        .font-pixel { font-family: 'Press Start 2P', monospace; }
        .card-bg-Fire { background: linear-gradient(135deg, #ef4444, #991b1b); border-color: #f87171; }
        .card-bg-Water { background: linear-gradient(135deg, #3b82f6, #1e40af); border-color: #60a5fa; }
        .card-bg-Grass { background: linear-gradient(135deg, #10b981, #065f46); border-color: #34d399; }
        .card-bg-Lightning { background: linear-gradient(135deg, #f59e0b, #b45309); border-color: #fbbf24; }
        .card-bg-Wild { background: linear-gradient(135deg, #8b5cf6, #5b21b6); border-color: #a78bfa; }
    </style>
</head>
<body class="min-h-screen flex flex-col justify-between p-3 md:p-6">

    <header class="bg-slate-900/90 border border-slate-800 rounded-2xl p-3 flex justify-between items-center shadow-xl mb-4">
        <div class="flex items-center gap-3">
            <span class="font-pixel text-yellow-400 text-xs">POKÉ-UNO</span>
            <span class="bg-purple-600 text-white text-[10px] px-2 py-0.5 rounded-full font-bold uppercase">(Online Arena)</span>
        </div>
    </header>

    <main class="max-w-5xl mx-auto w-full space-y-4">

        <div id="lobby-panel" class="bg-slate-900 border border-slate-800 rounded-2xl p-6 shadow-2xl max-w-md mx-auto space-y-5">
            <h2 class="font-pixel text-yellow-400 text-center text-sm">SELECT BATTLE MODE</h2>
            
            <div class="grid grid-cols-2 gap-2">
                <button onclick="switchTab('local')" id="tab-local" class="py-2 rounded-xl text-xs font-mono font-bold bg-yellow-500 text-slate-950 shadow">LOCAL VS BOTS</button>
                <button onclick="switchTab('online')" id="tab-online" class="py-2 rounded-xl text-xs font-mono font-bold bg-slate-800 text-slate-400 hover:text-white">ONLINE ROOMS</button>
            </div>

            <div id="panel-local" class="space-y-4">
                <div>
                    <label class="text-[10px] font-mono text-slate-400 uppercase">BOT OPPONENTS</label>
                    <select id="local-bot-select" class="w-full bg-slate-950 border border-slate-800 rounded-xl p-2 text-xs font-mono text-slate-200 mt-1">
                        <option value="1">1 BOT</option>
                        <option value="2">2 BOTS</option>
                        <option value="3" selected>3 BOTS</option>
                    </select>
                </div>
                <button onclick="startLocalBattle()" class="w-full bg-red-600 hover:bg-red-500 font-pixel text-xs text-white py-3 rounded-xl shadow-lg transition">LAUNCH BATTLE</button>
            </div>

            <div id="panel-online" class="hidden space-y-4">
                <div class="space-y-2">
                    <input id="online-name" type="text" value="Trainer 1" placeholder="Trainer Name" class="w-full bg-slate-950 border border-slate-800 rounded-xl p-2 text-xs text-yellow-400 font-bold">
                    <button onclick="createOnlineLobbyPHP()" class="w-full bg-blue-600 hover:bg-blue-500 font-mono text-xs font-bold py-2.5 rounded-xl shadow">CREATE ONLINE ROOM</button>
                </div>
                <hr class="border-slate-800">
                <div>
                    <div class="flex justify-between items-center text-[10px] font-mono text-slate-400 mb-2">
                        <span>PUBLIC LOBBIES</span>
                        <button onclick="fetchLobbies()" class="text-blue-400 hover:underline"><i class="fa-solid fa-rotate mr-1"></i>Refresh</button>
                    </div>
                    <div id="lobbies-list" class="max-h-32 overflow-y-auto space-y-1 bg-slate-950 p-2 rounded-xl border border-slate-800 text-xs font-mono text-slate-400">
                        <div class="text-center py-2 italic text-[10px]">Click refresh to fetch rooms</div>
                    </div>
                </div>
            </div>
        </div>

        <div id="arena-panel" class="hidden space-y-4">
            <div id="opponents-container" class="flex justify-around items-center bg-slate-900/80 p-3 rounded-2xl border border-slate-800"></div>

            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-6 grid grid-cols-1 md:grid-cols-3 gap-6 items-center shadow-2xl relative">
                <div class="md:col-span-2 flex items-center justify-center gap-6">
                    <div onclick="handleDrawClick()" class="w-24 h-36 bg-slate-950 border-2 border-red-500 rounded-xl flex flex-col items-center justify-center cursor-pointer hover:scale-105 transition shadow-2xl group">
                        <div class="w-10 h-10 rounded-full bg-red-600 border-2 border-black flex items-center justify-center shadow-md">
                            <div class="w-3 h-3 bg-white rounded-full"></div>
                        </div>
                        <span class="text-[9px] font-pixel text-slate-400 mt-3 group-hover:text-yellow-400">DRAW</span>
                    </div>

                    <div id="arena-discard" class="w-24 h-36 border-2 rounded-xl flex flex-col items-center justify-between p-2 shadow-2xl transition-all duration-300">
                        <span id="discard-color-label" class="text-[10px] font-bold uppercase tracking-wider">---</span>
                        <span id="discard-val-label" class="text-2xl font-black">--</span>
                        <i id="discard-icon-el" class="fa-solid fa-shield text-xs"></i>
                    </div>
                </div>

                <div class="space-y-3 bg-slate-950 p-4 rounded-xl border border-slate-850">
                    <div class="flex justify-between items-center text-xs font-mono">
                        <span>TURN: <strong id="arena-turn-name" class="text-yellow-400 font-bold">---</strong></span>
                        <span id="stack-counter" class="hidden bg-red-600 text-white text-[9px] px-2 py-0.5 rounded-full font-bold">DRAW +0</span>
                    </div>
                    <div class="flex gap-2">
                        <button onclick="toggleAudio()" id="btn-audio" class="flex-1 py-1.5 bg-slate-800 rounded-lg text-[10px] font-mono border border-slate-700 text-slate-300">
                            <i class="fa-solid fa-volume-high mr-1"></i>SOUND ON
                        </button>
                        <button onclick="triggerGotcha()" class="flex-1 py-1.5 bg-yellow-500 text-slate-950 font-bold rounded-lg text-[10px] font-mono shadow hover:bg-yellow-400">
                            GOTCHA!
                        </button>
                    </div>
                    <div id="arena-log" class="h-28 overflow-y-auto bg-slate-900 border border-slate-800 rounded-lg p-2 text-[10px] font-mono space-y-1 text-slate-300"></div>
                </div>
            </div>

            <div class="bg-slate-900 border border-slate-800 rounded-2xl p-4 space-y-2">
                <div class="flex justify-between items-center text-xs font-mono text-slate-400">
                    <span>YOUR HAND (<span id="arena-hand-count">0</span> CARDS)</span>
                    <button onclick="leaveArena()" class="text-red-400 text-[10px] hover:underline"><i class="fa-solid fa-arrow-left mr-1"></i>Leave Battle</button>
                </div>
                <div id="arena-hand" class="flex gap-2 overflow-x-auto py-2 px-1 scrollbar-thin"></div>
            </div>
        </div>
    </main>

    <div id="color-modal" class="hidden fixed inset-0 bg-black/80 flex items-center justify-center z-50 p-4">
        <div class="bg-slate-900 border border-slate-800 p-5 rounded-2xl text-center space-y-4 max-w-xs w-full">
            <h3 class="font-pixel text-xs text-yellow-400">CHOOSE WILD COLOR</h3>
            <div class="grid grid-cols-2 gap-2 text-xs font-bold">
                <button onclick="setWildChoice('Fire')" class="p-3 bg-red-600 rounded-xl hover:opacity-90">FIRE</button>
                <button onclick="setWildChoice('Water')" class="p-3 bg-blue-600 rounded-xl hover:opacity-90">WATER</button>
                <button onclick="setWildChoice('Grass')" class="p-3 bg-emerald-600 rounded-xl hover:opacity-90">GRASS</button>
                <button onclick="setWildChoice('Lightning')" class="p-3 bg-amber-500 text-slate-950 rounded-xl hover:opacity-90">LIGHTNING</button>
            </div>
        </div>
    </div>

    <script>
        let isAudioOn = true, audioCtx = null;
        let localState = { deck: [], discard: [], players: [], activeIdx: 0, direction: 1, pendingDraw: 0, wildColor: null, isOver: false, mode: 'local' };
        let pendingWildCardIdx = null;

        function playSound(freq = 440, type = 'sine', duration = 0.1) {
            if (!isAudioOn) return;
            try {
                if (!audioCtx) audioCtx = new (window.AudioContext || window.webkitAudioContext)();
                const osc = audioCtx.createOscillator();
                const gain = audioCtx.createGain();
                osc.type = type; osc.frequency.value = freq;
                osc.connect(gain); gain.connect(audioCtx.destination);
                gain.gain.setValueAtTime(0.1, audioCtx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.01, audioCtx.currentTime + duration);
                osc.start(); osc.stop(audioCtx.currentTime + duration);
            } catch(e){}
        }

        function toggleAudio() {
            isAudioOn = !isAudioOn;
            document.getElementById('btn-audio').innerHTML = isAudioOn ? '<i class="fa-solid fa-volume-high mr-1"></i>SOUND ON' : '<i class="fa-solid fa-volume-xmark mr-1"></i>MUTED';
        }

        function switchTab(t) {
            document.getElementById('panel-local').classList.toggle('hidden', t !== 'local');
            document.getElementById('panel-online').classList.toggle('hidden', t !== 'online');
            document.getElementById('tab-local').className = t === 'local' ? 'py-2 rounded-xl text-xs font-mono font-bold bg-yellow-500 text-slate-950 shadow' : 'py-2 rounded-xl text-xs font-mono font-bold bg-slate-800 text-slate-400';
            document.getElementById('tab-online').className = t === 'online' ? 'py-2 rounded-xl text-xs font-mono font-bold bg-yellow-500 text-slate-950 shadow' : 'py-2 rounded-xl text-xs font-mono font-bold bg-slate-800 text-slate-400';
        }

        function logArena(msg) {
            const el = document.getElementById('arena-log');
            el.innerHTML = `<div>> ${msg}</div>` + el.innerHTML;
        }

        function fetchLobbies() {
            fetch('index.php?api=list_rooms')
                .then(r => r.json())
                .then(data => {
                    const list = document.getElementById('lobbies-list');
                    if (data.rooms && data.rooms.length > 0) {
                        list.innerHTML = data.rooms.map(r => `<div class="flex justify-between items-center p-1.5 bg-slate-900 rounded border border-slate-800">
                            <span>${r.room_code} (${r.host_name})</span>
                            <span class="text-yellow-400 font-bold">${r.player_count}/${r.max_players}</span>
                        </div>`).join('');
                    } else {
                        list.innerHTML = '<div class="text-center py-2 italic text-[10px]">No active public rooms</div>';
                    }
                }).catch(() => {});
        }

        function createOnlineLobbyPHP() {
            const name = document.getElementById('online-name').value || 'Trainer 1';
            fetch('index.php?api=create_room', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ host_name: name, bot_count: 3, max_players: 4 })
            }).then(r => r.json()).then(data => {
                if (data.success) {
                    alert('Online Room Created! Room Code: ' + data.room_code);
                    fetchLobbies();
                }
            });
        }

        function startLocalBattle() {
            const botCount = parseInt(document.getElementById('local-bot-select').value);
            document.getElementById('lobby-panel').classList.add('hidden');
            document.getElementById('arena-panel').classList.remove('hidden');

            const colors = ['Fire', 'Water', 'Grass', 'Lightning'];
            let deck = [];
            colors.forEach(c => {
                for (let i = 1; i <= 9; i++) deck.push({ type: 'number', color: c, value: i, id: c + '_' + i });
                ['Skip', 'Reverse', '+2'].forEach(act => deck.push({ type: 'action', color: c, value: act, id: c + '_' + act }));
            });
            for (let i = 0; i < 4; i++) {
                deck.push({ type: 'wild', color: 'Wild', value: 'Wild', id: 'w_' + i });
                deck.push({ type: 'wild', color: 'Wild', value: 'Wild +4', id: 'w4_' + i });
            }
            deck.sort(() => Math.random() - 0.5);

            const botNames = ["Brock-Bot", "Misty-Bot", "Gary-Bot"];
            let players = [{ name: 'You', isBot: false, hand: [] }];
            for (let i = 0; i < botCount; i++) players.push({ name: botNames[i], isBot: true, hand: [] });

            players.forEach(p => { for (let k = 0; k < 7; k++) p.hand.push(deck.pop()); });
            let top = deck.pop();
            while (top.type === 'wild') { deck.unshift(top); top = deck.pop(); }

            localState = { deck, discard: [top], players, activeIdx: 0, direction: 1, pendingDraw: 0, wildColor: null, isOver: false, mode: 'local' };
            logArena(`Local battle launched! Top card: ${top.color} ${top.value}`);
            playSound(523, 'sine', 0.2);
            renderArena();
        }

        function renderArena() {
            const top = localState.discard[localState.discard.length - 1];
            const currentC = localState.wildColor || top.color;

            const discardEl = document.getElementById('arena-discard');
            discardEl.className = `w-24 h-36 border-2 rounded-xl flex flex-col items-center justify-between p-2 shadow-2xl card-bg-${currentC}`;
            document.getElementById('discard-color-label').textContent = currentC;
            document.getElementById('discard-val-label').textContent = top.value;

            document.getElementById('arena-turn-name').textContent = localState.players[localState.activeIdx].name;
            const stackCounter = document.getElementById('stack-counter');
            if (localState.pendingDraw > 0) {
                stackCounter.textContent = `DRAW +${localState.pendingDraw}`;
                stackCounter.classList.remove('hidden');
            } else stackCounter.classList.add('hidden');

            const oppContainer = document.getElementById('opponents-container');
            oppContainer.innerHTML = '';
            localState.players.forEach((p, idx) => {
                if (idx === 0) return;
                const isActive = (idx === localState.activeIdx);
                oppContainer.innerHTML += `<div class="p-2 rounded-xl border ${isActive ? 'border-yellow-400 bg-slate-800' : 'border-slate-800 bg-slate-950'} text-center min-w-[90px]">
                    <div class="text-[11px] font-bold text-slate-200">${p.name}</div>
                    <div class="text-[10px] font-mono text-yellow-400"><i class="fa-solid fa-cards mr-1"></i>${p.hand.length} Cards</div>
                </div>`;
            });

            const handEl = document.getElementById('arena-hand');
            handEl.innerHTML = '';
            document.getElementById('arena-hand-count').textContent = localState.players[0].hand.length;

            localState.players[0].hand.forEach((card, idx) => {
                const cDiv = document.createElement('div');
                cDiv.className = `min-w-[68px] h-28 border-2 rounded-xl p-2 flex flex-col justify-between items-center cursor-pointer transform hover:-translate-y-2 transition card-bg-${card.color}`;
                cDiv.innerHTML = `<span class="text-[8px] font-bold uppercase">${card.color}</span>
                    <span class="text-lg font-black">${card.value}</span>
                    <i class="fa-solid fa-shield text-[10px]"></i>`;
                cDiv.onclick = () => onCardPlay(idx);
                handEl.appendChild(cDiv);
            });

            if (localState.players[localState.activeIdx].isBot && !localState.isOver) {
                setTimeout(runLocalBot, 1100);
            }
        }

        function cardMatches(card) {
            const top = localState.discard[localState.discard.length - 1];
            if (card.type === 'wild') return true;
            const targetColor = localState.wildColor || top.color;
            return card.color === targetColor || card.value === top.value;
        }

        function onCardPlay(idx) {
            if (localState.activeIdx !== 0 || localState.isOver) return;
            const card = localState.players[0].hand[idx];
            if (!cardMatches(card)) { logArena(`Cannot play ${card.color} ${card.value}!`); return; }

            if (card.type === 'wild') {
                pendingWildCardIdx = idx;
                document.getElementById('color-modal').classList.remove('hidden');
                return;
            }
            commitPlayCard(0, idx, null);
        }

        function setWildChoice(c) {
            document.getElementById('color-modal').classList.add('hidden');
            if (pendingWildCardIdx !== null) {
                commitPlayCard(0, pendingWildCardIdx, c);
                pendingWildCardIdx = null;
            }
        }

        function commitPlayCard(pIdx, cardIdx, chosenWild) {
            const player = localState.players[pIdx];
            const card = player.hand.splice(cardIdx, 1)[0];
            localState.discard.push(card);

            if (card.type === 'wild') localState.wildColor = chosenWild || 'Fire';
            else localState.wildColor = null;

            if (card.value === '+2') localState.pendingDraw += 2;
            if (card.value === 'Wild +4') localState.pendingDraw += 4;

            let skip = (card.value === 'Skip');
            if (card.value === 'Reverse') {
                localState.direction *= -1;
                if (localState.players.length === 2) skip = true;
            }

            playSound(659, 'triangle', 0.15);
            logArena(`${player.name} played ${card.color} ${card.value}`);

            if (player.hand.length === 0) {
                logArena(`🏆 CHAMPION! ${player.name} cleared all cards!`);
                localState.isOver = true;
                renderArena();
                return;
            }
            stepTurn(skip ? 2 : 1);
        }

        function handleDrawClick() {
            if (localState.activeIdx !== 0 || localState.isOver) return;
            const player = localState.players[0];
            if (localState.pendingDraw > 0) {
                logArena(`You drew ${localState.pendingDraw} penalty cards!`);
                for (let i = 0; i < localState.pendingDraw; i++) player.hand.push(pullFromDeck());
                localState.pendingDraw = 0;
            } else {
                player.hand.push(pullFromDeck());
                logArena(`You drew a card.`);
            }
            playSound(330, 'sine', 0.1);
            stepTurn(1);
        }

        function pullFromDeck() {
            if (localState.deck.length === 0) {
                const top = localState.discard.pop();
                localState.deck = localState.discard.sort(() => Math.random() - 0.5);
                localState.discard = [top];
            }
            return localState.deck.pop();
        }

        function stepTurn(steps) {
            const total = localState.players.length;
            localState.activeIdx = (localState.activeIdx + (localState.direction * steps) + (total * 100)) % total;
            renderArena();
        }

        function runLocalBot() {
            if (localState.activeIdx === 0 || localState.isOver) return;
            const bot = localState.players[localState.activeIdx];

            if (localState.pendingDraw > 0) {
                logArena(`${bot.name} drew ${localState.pendingDraw} penalty cards!`);
                for (let i = 0; i < localState.pendingDraw; i++) bot.hand.push(pullFromDeck());
                localState.pendingDraw = 0;
                stepTurn(1);
                return;
            }

            const pIdx = bot.hand.findIndex(cardMatches);
            if (pIdx !== -1) {
                const card = bot.hand[pIdx];
                let cWild = null;
                if (card.type === 'wild') cWild = 'Fire';
                commitPlayCard(localState.activeIdx, pIdx, cWild);
            } else {
                bot.hand.push(pullFromDeck());
                logArena(`${bot.name} drew a card.`);
                stepTurn(1);
            }
        }

        function triggerGotcha() {
            playSound(880, 'square', 0.3);
            logArena(`⚡ GOTCHA! Declared!`);
        }

        function leaveArena() {
            document.getElementById('arena-panel').classList.add('hidden');
            document.getElementById('lobby-panel').classList.remove('hidden');
        }
    </script>
</body>
</html>
