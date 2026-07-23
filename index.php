<?php
require_once __DIR__ . '/log.php';
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}
$roomsDir = __DIR__ . '/rooms';
if (!is_dir($roomsDir)) {
    @mkdir($roomsDir, 0777, true);
}
function getRoomPath($code) {
    global $roomsDir;
    $clean = preg_replace('/[^A-Z0-9]/', '', strtoupper($code));
    return $roomsDir . '/' . $clean . '.json';
}
function loadRoom($code) {
    $path = getRoomPath($code);
    if (!file_exists($path)) return null;
    $data = file_get_contents($path);
    return json_decode($data, true);
}
function saveRoom($code, $roomData) {
    $path = getRoomPath($code);
    file_put_contents($path, json_encode($roomData, JSON_PRETTY_PRINT), LOCK_EX);
}
function buildServerDeck() {
    $colors = ['Fire', 'Water', 'Grass', 'Lightning'];
    $deck = [];
    foreach ($colors as $color) {
        for ($i = 1; $i <= 9; $i++) {
            $deck[] = ['type' => 'number', 'color' => $color, 'value' => (string)$i, 'id' => $color . '_' . $i . '_a'];
            $deck[] = ['type' => 'number', 'color' => $color, 'value' => (string)$i, 'id' => $color . '_' . $i . '_b'];
        }
        $actions = [
            ['value' => 'Skip', 'icon' => 'fa-ban'],
            ['value' => 'Reverse', 'icon' => 'fa-right-left'],
            ['value' => '+2', 'icon' => 'fa-plus']
        ];
        foreach ($actions as $act) {
            $deck[] = ['type' => 'action', 'color' => $color, 'value' => $act['value'], 'actionIcon' => $act['icon'], 'id' => $color . '_' . $act['value'] . '_a'];
            $deck[] = ['type' => 'action', 'color' => $color, 'value' => $act['value'], 'actionIcon' => $act['icon'], 'id' => $color . '_' . $act['value'] . '_b'];
        }
    }
    for ($i = 0; $i < 4; $i++) {
        $deck[] = ['type' => 'wild', 'color' => 'Wild', 'value' => 'Wild', 'id' => 'wild_' . $i];
        $deck[] = ['type' => 'wild', 'color' => 'Wild', 'value' => 'Wild +4', 'id' => 'wild_4_' . $i];
    }
    shuffle($deck);
    return $deck;
}
function checkRoomPlacements(&$room) {
    if (!isset($room['rankings'])) $room['rankings'] = [];
    foreach ($room['players'] as $p) {
        if (count($p['hand']) === 0 && !in_array($p['id'], $room['rankings'])) {
            $room['rankings'][] = $p['id'];
            $rankPos = count($room['rankings']);
            $ordinals = ["1st", "2nd", "3rd", "4th"];
            $icons = ["🏆", "🥈", "🥉", "🏅"];
            $ordStr = $ordinals[$rankPos - 1] ?? ($rankPos . "th");
            $iconStr = $icons[$rankPos - 1] ?? "🏅";
            $room['logs'][] = "$iconStr AUTO-WIN DECLARATION: " . $p['name'] . " cleared all cards and claimed " . $ordStr . " Place!";
        }
    }
    $activePlayers = array_filter($room['players'], function($p) {
        return count($p['hand']) > 0;
    });
    if (count($activePlayers) <= 1) {
        if (count($activePlayers) === 1) {
            $lastP = reset($activePlayers);
            if (!in_array($lastP['id'], $room['rankings'])) {
                $room['rankings'][] = $lastP['id'];
            }
        }
        $room['match_active'] = false;
        $room['status'] = 'finished';
        if (count($room['rankings']) > 0) {
            foreach ($room['players'] as $p) {
                if ($p['id'] === $room['rankings'][0]) {
                    $room['winner'] = $p['name'];
                    break;
                }
            }
        }
        $room['logs'][] = "🎮 MATCH COMPLETED! All placements decided!";
    }
}

function advanceRoomTurn(&$room, $skipExtra = 0) {
    $pCount = count($room['players']);
    if ($pCount === 0) return;
    $steps = 1 + $skipExtra;
    $curr = $room['active_player_index'];
    for ($s = 0; $s < $steps; $s++) {
        $attempts = 0;
        do {
            $curr = ($curr + $room['direction'] + ($pCount * 100)) % $pCount;
            $attempts++;
        } while (count($room['players'][$curr]['hand']) === 0 && $attempts < $pCount);
    }
    $room['active_player_index'] = $curr;
}

function runServerBotTurns(&$room) {
    if (!$room['match_active']) return;
    $maxSafety = 10;
    while ($maxSafety-- > 0 && $room['match_active']) {
        $activeIdx = $room['active_player_index'];
        if (!isset($room['players'][$activeIdx])) break;
        if (count($room['players'][$activeIdx]['hand']) === 0) {
            advanceRoomTurn($room);
            if ($room['active_player_index'] === $activeIdx) break;
            continue;
        }
        $activePlayer = &$room['players'][$activeIdx];
        if (!$activePlayer['is_bot']) break;
        if ($room['pending_draw'] > 0) {
            $stackableIdx = -1;
            foreach ($activePlayer['hand'] as $idx => $card) {
                if ($card['value'] === '+2' || $card['value'] === 'Wild +4') {
                    $stackableIdx = $idx;
                    break;
                }
            }
            if ($stackableIdx !== -1) {
                $chosenCard = $activePlayer['hand'][$stackableIdx];
                array_splice($activePlayer['hand'], $stackableIdx, 1);
                $room['discard_pile'][] = $chosenCard;
                if ($chosenCard['type'] === 'wild') {
                    $counts = ['Fire' => 0, 'Water' => 0, 'Grass' => 0, 'Lightning' => 0];
                    foreach ($activePlayer['hand'] as $c) {
                        if (isset($counts[$c['color']])) $counts[$c['color']]++;
                    }
                    arsort($counts);
                    $room['active_wild_type'] = key($counts);
                }
                if ($chosenCard['value'] === '+2') $room['pending_draw'] += 2;
                if ($chosenCard['value'] === 'Wild +4') $room['pending_draw'] += 4;
                $room['logs'][] = "⚡ " . $activePlayer['name'] . " STACKS " . $chosenCard['value'] . "!";
            } else {
                $room['logs'][] = "⚡ " . $activePlayer['name'] . " draws " . $room['pending_draw'] . " penalty cards!";
                for ($i = 0; $i < $room['pending_draw']; $i++) {
                    if (count($room['deck']) === 0 && count($room['discard_pile']) > 1) {
                        $top = array_pop($room['discard_pile']);
                        $room['deck'] = $room['discard_pile'];
                        shuffle($room['deck']);
                        $room['discard_pile'] = [$top];
                    }
                    if (count($room['deck']) > 0) {
                        $activePlayer['hand'][] = array_pop($room['deck']);
                    }
                }
                $room['pending_draw'] = 0;
            }
            checkRoomPlacements($room);
            if (!$room['match_active']) break;
            advanceRoomTurn($room);
        } else {
            $topCard = end($room['discard_pile']);
            $playableIdx = -1;
            foreach ($activePlayer['hand'] as $idx => $card) {
                $canPlay = false;
                if ($card['type'] === 'wild') $canPlay = true;
                else if ($room['active_wild_type']) $canPlay = ($card['color'] === $room['active_wild_type']);
                else $canPlay = ($card['color'] === $topCard['color'] || $card['value'] === $topCard['value']);
                if ($canPlay) {
                    $playableIdx = $idx;
                    break;
                }
            }
            if ($playableIdx !== -1) {
                $chosenCard = $activePlayer['hand'][$playableIdx];
                array_splice($activePlayer['hand'], $playableIdx, 1);
                $room['discard_pile'][] = $chosenCard;
                if ($chosenCard['type'] === 'wild') {
                    $counts = ['Fire' => 0, 'Water' => 0, 'Grass' => 0, 'Lightning' => 0];
                    foreach ($activePlayer['hand'] as $c) {
                        if (isset($counts[$c['color']])) $counts[$c['color']]++;
                    }
                    arsort($counts);
                    $room['active_wild_type'] = key($counts);
                } else {
                    $room['active_wild_type'] = null;
                }
                $skipExtra = 0;
                if ($chosenCard['value'] === '+2') $room['pending_draw'] += 2;
                else if ($chosenCard['value'] === 'Wild +4') $room['pending_draw'] += 4;
                else if ($chosenCard['value'] === 'Skip') $skipExtra = 1;
                else if ($chosenCard['value'] === 'Reverse') {
                    $room['direction'] *= -1;
                    if (count($room['players']) === 2) $skipExtra = 1;
                }
                $room['logs'][] = "🤖 " . $activePlayer['name'] . " played " . $chosenCard['color'] . " " . $chosenCard['value'];
                checkRoomPlacements($room);
                if (!$room['match_active']) break;
                advanceRoomTurn($room, $skipExtra);
            } else {
                if (count($room['deck']) === 0 && count($room['discard_pile']) > 1) {
                    $top = array_pop($room['discard_pile']);
                    $room['deck'] = $room['discard_pile'];
                    shuffle($room['deck']);
                    $room['discard_pile'] = [$top];
                }
                if (count($room['deck']) > 0) {
                    $drawn = array_pop($room['deck']);
                    $activePlayer['hand'][] = $drawn;
                    $room['logs'][] = "🤖 " . $activePlayer['name'] . " drew a card.";
                }
                checkRoomPlacements($room);
                if (!$room['match_active']) break;
                advanceRoomTurn($room);
            }
        }
    }
}
if (isset($_GET['api']) || $_SERVER['REQUEST_METHOD'] === 'POST') {
    header("Content-Type: application/json");
    $raw = file_get_contents("php://input");
    $input = json_decode($raw, true) ?: [];
    $action = $_GET['api'] ?? ($input['action'] ?? '');
    if ($action === 'list_rooms') {
        $files = glob($roomsDir . '/*.json');
        $roomsList = [];
        foreach ($files as $file) {
            $data = json_decode(file_get_contents($file), true);
            if ($data && ($data['is_public'] ?? true) && $data['status'] === 'waiting') {
                $roomsList[] = [
                    'room_code' => $data['room_code'],
                    'host_name' => $data['host_name'],
                    'player_count' => count($data['players']),
                    'max_players' => $data['max_players']
                ];
            }
        }
        echo json_encode(['success' => true, 'rooms' => $roomsList]);
        exit;
    }
    if ($action === 'create_room') {
        $code = substr(str_shuffle("ABCDEFGHJKLMNPQRSTUVWXYZ23456789"), 0, 5);
        $hostName = trim($input['host_name'] ?? 'Trainer 1');
        $partner = $input['partner'] ?? 'Pikachu';
        $maxPlayers = intval($input['max_players'] ?? 2);
        $botCount = intval($input['bot_count'] ?? 0);
        $isPublic = isset($input['is_public']) ? (bool)$input['is_public'] : true;
        $players = [];
        $players[] = [
            'id' => 'p_1',
            'name' => $hostName . " ($partner)",
            'is_bot' => false,
            'hand' => [],
            'gotcha_declared' => false
        ];
        $botNames = ["Brock-Bot", "Misty-Bot", "Gary-Bot"];
        for ($i = 0; $i < $botCount; $i++) {
            if (count($players) < $maxPlayers) {
                $players[] = [
                    'id' => 'bot_' . ($i + 1),
                    'name' => $botNames[$i],
                    'is_bot' => true,
                    'hand' => [],
                    'gotcha_declared' => false
                ];
            }
        }
        $deck = buildServerDeck();
        $room = [
            'room_code' => $code,
            'status' => (count($players) >= $maxPlayers) ? 'playing' : 'waiting',
            'host_name' => $hostName,
            'max_players' => $maxPlayers,
            'is_public' => $isPublic,
            'players' => $players,
            'rankings' => [],
            'deck' => $deck,
            'discard_pile' => [],
            'active_player_index' => 0,
            'direction' => 1,
            'pending_draw' => 0,
            'active_wild_type' => null,
            'match_active' => false,
            'winner' => null,
            'logs' => ["Lobby $code created by $hostName."]
        ];
        if ($room['status'] === 'playing') {
            foreach ($room['players'] as &$p) {
                for ($k = 0; $k < 7; $k++) $p['hand'][] = array_pop($room['deck']);
            }
            $initialCard = array_pop($room['deck']);
            while ($initialCard['type'] === 'wild' || $initialCard['type'] === 'action') {
                array_unshift($room['deck'], $initialCard);
                $initialCard = array_pop($room['deck']);
            }
            $room['discard_pile'][] = $initialCard;
            $room['match_active'] = true;
            $room['logs'][] = "Match started! Top card: " . $initialCard['color'] . " " . $initialCard['value'];
        }
        saveRoom($code, $room);
        echo json_encode(['success' => true, 'room_code' => $code, 'player_id' => 'p_1']);
        exit;
    }
    if ($action === 'leave_room') {
        $code = strtoupper(trim($input['room_code'] ?? ''));
        $pid = trim($input['player_id'] ?? '');
        $room = loadRoom($code);
        if ($room) {
            foreach ($room['players'] as $idx => $p) {
                if ($p['id'] === $pid) {
                    $room['logs'][] = "🚪 " . $p['name'] . " left the room.";
                    array_splice($room['players'], $idx, 1);
                    break;
                }
            }
            if (count($room['players']) === 0) {
                deleteRoom($code);
            } else {
                checkRoomPlacements($room);
                saveRoom($code, $room);
            }
        }
        echo json_encode(['success' => true]);
        exit;
    }
    if ($action === 'join_room') {
        $code = strtoupper(trim($input['room_code'] ?? ''));
        $playerName = trim($input['player_name'] ?? 'Challenger');
        $partner = $input['partner'] ?? 'Pikachu';
        $room = loadRoom($code);
        if (!$room) {
            echo json_encode(['success' => false, 'message' => 'Room not found!']);
            exit;
        }
        if (count($room['players']) >= $room['max_players']) {
            echo json_encode(['success' => false, 'message' => 'Room is full!']);
            exit;
        }
        $newId = 'p_' . (count($room['players']) + 1);
        $room['players'][] = [
            'id' => $newId,
            'name' => $playerName . " ($partner)",
            'is_bot' => false,
            'hand' => [],
            'gotcha_declared' => false
        ];
        $room['logs'][] = "$playerName joined the lobby!";
        if (count($room['players']) >= $room['max_players']) {
            $room['status'] = 'playing';
            foreach ($room['players'] as &$p) {
                for ($k = 0; $k < 7; $k++) $p['hand'][] = array_pop($room['deck']);
            }
            $initialCard = array_pop($room['deck']);
            while ($initialCard['type'] === 'wild' || $initialCard['type'] === 'action') {
                array_unshift($room['deck'], $initialCard);
                $initialCard = array_pop($room['deck']);
            }
            $room['discard_pile'][] = $initialCard;
            $room['match_active'] = true;
            $room['logs'][] = "All players ready! Poke UNO begins!";
        }
        saveRoom($code, $room);
        echo json_encode(['success' => true, 'room_code' => $code, 'player_id' => $newId]);
        exit;
    }
    if ($action === 'get_state') {
        $code = strtoupper(trim($input['room_code'] ?? ''));
        $playerId = $input['player_id'] ?? '';
        $room = loadRoom($code);
        if (!$room) {
            echo json_encode(['success' => false, 'message' => 'Room not found']);
            exit;
        }
        if ($room['match_active']) {
            runServerBotTurns($room);
            saveRoom($code, $room);
        }
        $sanitizedPlayers = [];
        foreach ($room['players'] as $p) {
            $handData = ($p['id'] === $playerId) ? $p['hand'] : array_fill(0, count($p['hand']), ['hidden' => true]);
            $sanitizedPlayers[] = [
                'id' => $p['id'],
                'name' => $p['name'],
                'is_bot' => $p['is_bot'],
                'hand_count' => count($p['hand']),
                'hand' => $handData,
                'gotcha_declared' => $p['gotcha_declared'] ?? false
            ];
        }
        echo json_encode([
            'success' => true,
            'room_code' => $room['room_code'],
            'status' => $room['status'],
            'match_active' => $room['match_active'],
            'winner' => $room['winner'] ?? null,
            'rankings' => $room['rankings'] ?? [],
            'active_player_index' => $room['active_player_index'],
            'direction' => $room['direction'],
            'pending_draw' => $room['pending_draw'],
            'active_wild_type' => $room['active_wild_type'],
            'top_card' => end($room['discard_pile']),
            'deck_count' => count($room['deck']),
            'pile_count' => count($room['discard_pile']),
            'players' => $sanitizedPlayers,
            'logs' => array_slice($room['logs'], -15)
        ]);
        exit;
    }
    if ($action === 'play_card') {
        $code = strtoupper(trim($input['room_code'] ?? ''));
        $playerId = $input['player_id'] ?? '';
        $cardId = $input['card_id'] ?? '';
        $chosenWildColor = $input['wild_color'] ?? null;
        $room = loadRoom($code);
        if (!$room || !$room['match_active']) {
            echo json_encode(['success' => false, 'message' => 'Match not active']);
            exit;
        }
        $activeIdx = $room['active_player_index'];
        $activePlayer = &$room['players'][$activeIdx];
        if ($activePlayer['id'] !== $playerId) {
            echo json_encode(['success' => false, 'message' => 'Not your turn!']);
            exit;
        }
        $foundIdx = -1;
        foreach ($activePlayer['hand'] as $idx => $c) {
            if ($c['id'] === $cardId) {
                $foundIdx = $idx;
                break;
            }
        }
        if ($foundIdx === -1) {
            echo json_encode(['success' => false, 'message' => 'Card not in hand!']);
            exit;
        }
        $chosenCard = $activePlayer['hand'][$foundIdx];
        array_splice($activePlayer['hand'], $foundIdx, 1);
        $room['discard_pile'][] = $chosenCard;
        if ($chosenCard['type'] === 'wild') {
            $room['active_wild_type'] = $chosenWildColor ?: 'Fire';
        } else {
            $room['active_wild_type'] = null;
        }
        $skipExtra = 0;
        if ($chosenCard['value'] === '+2') $room['pending_draw'] += 2;
        else if ($chosenCard['value'] === 'Wild +4') $room['pending_draw'] += 4;
        else if ($chosenCard['value'] === 'Skip') $skipExtra = 1;
        else if ($chosenCard['value'] === 'Reverse') {
            $room['direction'] *= -1;
            if (count($room['players']) === 2) $skipExtra = 1;
        }
        $room['logs'][] = "🎮 " . $activePlayer['name'] . " played " . $chosenCard['color'] . " " . $chosenCard['value'];
        checkRoomPlacements($room);
        if ($room['match_active']) {
            advanceRoomTurn($room, $skipExtra);
            runServerBotTurns($room);
        }
        saveRoom($code, $room);
        echo json_encode(['success' => true]);
        exit;
    }
    if ($action === 'draw_card') {
        $code = strtoupper(trim($input['room_code'] ?? ''));
        $playerId = $input['player_id'] ?? '';
        $room = loadRoom($code);
        if (!$room || !$room['match_active']) {
            echo json_encode(['success' => false, 'message' => 'Match not active']);
            exit;
        }
        $activeIdx = $room['active_player_index'];
        $activePlayer = &$room['players'][$activeIdx];
        if ($activePlayer['id'] !== $playerId) {
            echo json_encode(['success' => false, 'message' => 'Not your turn!']);
            exit;
        }
        if ($room['pending_draw'] > 0) {
            $room['logs'][] = "🎮 " . $activePlayer['name'] . " drew " . $room['pending_draw'] . " penalty cards!";
            for ($i = 0; $i < $room['pending_draw']; $i++) {
                if (count($room['deck']) === 0 && count($room['discard_pile']) > 1) {
                    $top = array_pop($room['discard_pile']);
                    $room['deck'] = $room['discard_pile'];
                    shuffle($room['deck']);
                    $room['discard_pile'] = [$top];
                }
                if (count($room['deck']) > 0) {
                    $activePlayer['hand'][] = array_pop($room['deck']);
                }
            }
            $room['pending_draw'] = 0;
        } else {
            if (count($room['deck']) === 0 && count($room['discard_pile']) > 1) {
                $top = array_pop($room['discard_pile']);
                $room['deck'] = $room['discard_pile'];
                shuffle($room['deck']);
                $room['discard_pile'] = [$top];
            }
            if (count($room['deck']) > 0) {
                $activePlayer['hand'][] = array_pop($room['deck']);
                $room['logs'][] = "🎮 " . $activePlayer['name'] . " drew a card.";
            }
        }
        advanceRoomTurn($room);
        runServerBotTurns($room);
        saveRoom($code, $room);
        echo json_encode(['success' => true]);
        exit;
    }
    echo json_encode(['success' => false, 'message' => 'Invalid action']);
    exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Poké-UNO</title>
    <meta name="description" content="A Pokémon-themed UNO card game built with PHP and vanilla JavaScript. Play against AI bots in local matches or connect with other players in online room.">
    <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><circle cx='50' cy='50' r='46' fill='%23ef4444' stroke='%23000' stroke-width='8'/><path d='M4 50 h92' stroke='%23000' stroke-width='8'/><path d='M4 50 A46 46 0 0 0 96 50 Z' fill='%23ffffff' stroke='%23000' stroke-width='8'/><path d='M4 50 h92' stroke='%23000' stroke-width='8'/><circle cx='50' cy='50' r='14' fill='%23ffffff' stroke='%23000' stroke-width='8'/><circle cx='50' cy='50' r='6' fill='%23000'/></svg>">
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;600;700;800&family=Press+Start+2P&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    fontFamily: {
                        sans: ['Inter', 'sans-serif'],
                        mono: ['"Press Start 2P"', 'monospace'],
                    }
                }
            }
        }
    </script>
    <style>
        *::-webkit-scrollbar {
            width: 6px;
            height: 6px;
        }
        *::-webkit-scrollbar-track {
            background: #020617;
            border-radius: 999px;
        }
        *::-webkit-scrollbar-thumb {
            background-color: #334155;
            border-radius: 999px;
            border: 1px solid #020617;
            transition: background-color 0.2s ease;
        }
        *::-webkit-scrollbar-thumb:hover {
            background-color: #475569;
        }
        * {
            scrollbar-width: thin;
            scrollbar-color: #334155 #020617;
        }
        .glow-btn {
            box-shadow: 0 0 15px rgba(241, 196, 15, 0.4);
            animation: pulseGlow 1.5s infinite alternate;
        }
        @keyframes pulseGlow {
            0% { transform: scale(1); box-shadow: 0 0 10px rgba(241, 196, 15, 0.4); }
            100% { transform: scale(1.05); box-shadow: 0 0 25px rgba(241, 196, 15, 0.8); }
        }
        .tutorial-highlight {
            border-color: 
            box-shadow: 0 0 25px 
            transform: scale(1.08) !important;
            z-index: 50 !important;
        }
        .poke-card-inner {
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.3), 0 4px 6px -2px rgba(0, 0, 0, 0.05);
            transition: all 0.2s ease-in-out;
        }
        .poke-card-inner:hover {
            transform: translateY(-8px);
            box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.5), 0 10px 10px -5px rgba(0, 0, 0, 0.04);
        }
        @media (max-width: 639px) {
            html {
                font-size: 13px;
            }
            .text-2xl { font-size: 1.25rem !important; }
            .text-xl { font-size: 1.05rem !important; }
            .text-lg { font-size: 0.95rem !important; }
            .text-base { font-size: 0.85rem !important; }
            .text-sm { font-size: 0.78rem !important; }
            .text-xs { font-size: 0.68rem !important; }
            .text-\[10px\] { font-size: 8px !important; }
            .text-\[9px\] { font-size: 7.5px !important; }
            .text-\[8px\] { font-size: 6.5px !important; }
            .text-\[7px\] { font-size: 6px !important; }
                font-size: 8.5px !important;
                line-height: 1.35 !important;
            }
                font-size: 11px !important;
            }
        }
    </style>
</head>
<body class="bg-slate-950 text-slate-100 min-h-screen font-sans flex flex-col justify-between overflow-x-hidden">
    <div id="toast-notification" class="fixed top-5 left-1/2 -translate-x-1/2 bg-slate-900 border border-yellow-500 text-yellow-400 px-5 py-3 rounded-2xl text-xs font-mono tracking-wide shadow-2xl hidden z-[100] transition-opacity duration-300 opacity-0 flex items-center gap-2">
        <i class="fa-solid fa-circle-info text-yellow-500 animate-pulse text-sm"></i>
        <span id="toast-message">Message</span>
    </div>
    <div id="home-screen" class="min-h-screen flex flex-col items-center justify-center p-4 relative overflow-hidden bg-slate-950 select-none">
        <div class="absolute w-[450px] h-[450px] bg-red-600/10 rounded-full blur-[120px] -top-32 -left-32 pointer-events-none"></div>
        <div class="absolute w-[450px] h-[450px] bg-yellow-500/10 rounded-full blur-[120px] -bottom-32 -right-32 pointer-events-none"></div>
        <div class="max-w-sm w-full bg-slate-900/95 border border-slate-800 rounded-3xl p-5 md:p-6 space-y-4 shadow-2xl z-10 backdrop-blur-md relative">
            <div class="flex items-center justify-center gap-3">
                <div class="w-10 h-10 bg-red-600 rounded-full border-[3px] border-black relative flex items-center justify-center animate-bounce shadow-md shadow-red-950/40">
                    <div class="w-10 h-[3px] bg-black absolute"></div>
                    <div class="w-3 h-3 bg-white border-2 border-black rounded-full z-10"></div>
                </div>
                <div>
                    <h1 class="font-mono text-sm md:text-base tracking-wider text-yellow-400 font-extrabold uppercase leading-none">POKÉ-UNO</h1>
                    <p class="text-[8px] text-slate-400 font-bold tracking-widest uppercase mt-1">Poke UNO</p>
                </div>
            </div>
            <div class="space-y-1.5 text-center">
                <label class="block text-[9px] font-mono tracking-wider text-slate-400 uppercase">CHOOSE YOUR PARTNER</label>
                <div class="flex justify-center gap-2.5">
                    <button onclick="selectStarter('Pikachu')" id="starter-Pikachu" class="w-10 h-10 rounded-full bg-slate-950 border-2 border-yellow-400 flex items-center justify-center transition transform scale-110 shadow-lg shadow-yellow-500/10">
                        <i class="fa-solid fa-bolt text-yellow-500 text-sm"></i>
                    </button>
                    <button onclick="selectStarter('Charmander')" id="starter-Charmander" class="w-10 h-10 rounded-full bg-slate-950 border border-slate-850 hover:border-red-500 flex items-center justify-center transition-all duration-300 opacity-60 hover:opacity-100">
                        <i class="fa-solid fa-fire text-red-500 text-sm"></i>
                    </button>
                    <button onclick="selectStarter('Squirtle')" id="starter-Squirtle" class="w-10 h-10 rounded-full bg-slate-950 border border-slate-850 hover:border-blue-500 flex items-center justify-center transition-all duration-300 opacity-60 hover:opacity-100">
                        <i class="fa-solid fa-water text-blue-500 text-sm"></i>
                    </button>
                    <button onclick="selectStarter('Bulbasaur')" id="starter-Bulbasaur" class="w-10 h-10 rounded-full bg-slate-950 border border-slate-850 hover:border-emerald-500 flex items-center justify-center transition-all duration-300 opacity-60 hover:opacity-100">
                        <i class="fa-solid fa-leaf text-emerald-500 text-sm"></i>
                    </button>
                </div>
                <p id="selected-starter-label" class="text-[9px] font-mono text-yellow-400 font-semibold tracking-widest uppercase pt-1">Partner: Pikachu</p>
            </div>
            <div class="space-y-1.5">
                <label class="block text-center text-[9px] font-mono tracking-wider text-slate-400 uppercase">GAME BATTLE MODE</label>
                <input type="hidden" id="home-game-mode" value="bot">
                <div class="grid grid-cols-3 gap-1 bg-slate-950 p-1 rounded-xl border border-slate-850">
                    <button onclick="selectMenuMode('bot')" id="mode-btn-bot" class="py-1.5 rounded-lg text-[10px] font-bold transition font-mono bg-yellow-500 text-slate-950 shadow-md">VS BOT</button>
                    <button onclick="selectMenuMode('local')" id="mode-btn-local" class="py-1.5 rounded-lg text-[10px] font-bold transition font-mono text-slate-400 hover:text-slate-200">LOCAL</button>
                    <button onclick="selectMenuMode('online')" id="mode-btn-online" class="py-1.5 rounded-lg text-[10px] font-bold transition font-mono text-slate-400 hover:text-slate-200">ONLINE</button>
                </div>
            </div>
            <div id="home-bot-count-div" class="space-y-1.5">
                <label class="block text-center text-[9px] font-mono tracking-wider text-slate-400 uppercase">OPPONENTS</label>
                <div class="flex gap-1.5">
                    <button onclick="setHomeBotCount(1)" id="home-bot-btn-1" class="flex-1 py-1 px-2 rounded-lg text-[10px] font-mono border border-slate-850 bg-slate-950 text-slate-400 hover:bg-slate-900 transition">1 BOT</button>
                    <button onclick="setHomeBotCount(2)" id="home-bot-btn-2" class="flex-1 py-1 px-2 rounded-lg text-[10px] font-mono border border-slate-850 bg-slate-950 text-slate-400 hover:bg-slate-900 transition">2 BOTS</button>
                    <button onclick="setHomeBotCount(3)" id="home-bot-btn-3" class="flex-1 py-1 px-2 rounded-lg text-[10px] font-mono bg-yellow-500 text-slate-950 border border-yellow-400 font-bold transition">3 BOTS</button>
                </div>
            </div>
            <div id="home-online-lobby-div" class="hidden space-y-2.5">
                <div class="flex gap-1.5 bg-slate-950 p-1 rounded-xl border border-slate-850">
                    <button onclick="switchOnlineTab('create')" id="tab-btn-create" class="flex-1 py-1 rounded-lg text-[9px] font-bold font-mono bg-blue-600 text-white">CREATE ROOM</button>
                    <button onclick="switchOnlineTab('join')" id="tab-btn-join" class="flex-1 py-1 rounded-lg text-[9px] font-bold font-mono text-slate-400 hover:text-slate-200">JOIN ROOM</button>
                </div>
                <div id="online-create-panel" class="space-y-2">
                    <div class="grid grid-cols-2 gap-1.5">
                        <div>
                            <span class="text-[8px] font-mono text-slate-400 uppercase">TRAINER NAME</span>
                            <input id="create-host-name" type="text" value="Trainer 1" class="w-full bg-slate-950 border border-slate-850 rounded-lg py-1 px-2 text-[10px] text-yellow-400 font-bold focus:outline-none">
                        </div>
                        <div>
                            <span class="text-[8px] font-mono text-slate-400 uppercase">PLAYERS</span>
                            <select id="create-max-players" class="w-full bg-slate-950 border border-slate-850 rounded-lg py-1 px-2 text-[10px] text-slate-300 focus:outline-none">
                                <option value="2">2 PLAYERS</option>
                                <option value="3">3 PLAYERS</option>
                                <option value="4" selected>4 PLAYERS</option>
                            </select>
                        </div>
                    </div>
                    <div class="grid grid-cols-2 gap-1.5">
                        <div>
                            <span class="text-[8px] font-mono text-slate-400 uppercase">FILL BOTS</span>
                            <select id="create-bot-count" class="w-full bg-slate-950 border border-slate-850 rounded-lg py-1 px-2 text-[10px] text-slate-300 focus:outline-none">
                                <option value="0">NO BOTS</option>
                                <option value="1">1 BOT</option>
                                <option value="2">2 BOTS</option>
                                <option value="3">3 BOTS</option>
                            </select>
                        </div>
                        <div>
                            <span class="text-[8px] font-mono text-slate-400 uppercase">VISIBILITY</span>
                            <select id="create-room-visibility" class="w-full bg-slate-950 border border-slate-850 rounded-lg py-1 px-2 text-[10px] text-slate-300 focus:outline-none">
                                <option value="true" selected>🌐 PUBLIC</option>
                                <option value="false">🔒 PRIVATE</option>
                            </select>
                        </div>
                    </div>
                    <button onclick="executeCreateRoomPHP()" class="w-full bg-blue-600 hover:bg-blue-500 py-1.5 rounded-lg text-[9px] font-mono font-bold text-white transition shadow-md mt-1">
                        <i class="fa-solid fa-plus mr-1"></i>CREATE LOBBY
                    </button>
                </div>
                <div id="online-join-panel" class="hidden space-y-2">
                    <div class="flex gap-1.5">
                        <input id="join-room-code-input" type="text" placeholder="ENTER CODE" class="w-1/2 bg-slate-950 border border-slate-850 rounded-lg py-1 px-2 text-[10px] text-center font-bold tracking-widest text-yellow-400 focus:outline-none uppercase">
                        <input id="join-player-name-input" type="text" placeholder="YOUR NAME" value="Challenger" class="w-1/2 bg-slate-950 border border-slate-850 rounded-lg py-1 px-2 text-[10px] text-slate-200 focus:outline-none">
                    </div>
                    <button onclick="executeJoinRoomPHP()" class="w-full bg-green-600 hover:bg-green-500 py-1.5 rounded-lg text-[9px] font-mono font-bold text-white transition shadow-md">
                        <i class="fa-solid fa-right-to-bracket mr-1"></i>JOIN ROOM NOW
                    </button>
                    <div class="space-y-1">
                        <div class="flex justify-between items-center text-[8px] font-mono text-slate-400">
                            <span>PUBLIC LOBBIES</span>
                            <button onclick="refreshPublicRoomsPHP()" class="text-blue-400 hover:underline"><i class="fa-solid fa-rotate mr-1"></i>Refresh</button>
                        </div>
                        <div id="public-rooms-list" class="max-h-20 overflow-y-auto space-y-1 bg-slate-950 p-1.5 rounded-lg border border-slate-850">
                            <span class="text-[8px] text-slate-500 italic block text-center py-1">Click refresh to scan rooms...</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="flex flex-col gap-1.5 pt-2">
                <button onclick="enterBattleArena()" class="w-full bg-gradient-to-r from-red-600 to-yellow-500 hover:from-red-500 hover:to-yellow-400 text-white font-bold py-2.5 px-4 rounded-xl text-xs font-mono tracking-widest transition glow-btn uppercase">
                    <i class="fa-solid fa-gamepad mr-1 animate-bounce"></i>START BATTLE
                </button>
                <button onclick="startInteractiveTutorial()" class="w-full bg-slate-850 hover:bg-slate-800 text-yellow-400 border border-slate-750 font-bold py-2 px-4 rounded-xl text-[9px] font-mono tracking-widest transition uppercase">
                    <i class="fa-solid fa-graduation-cap mr-1"></i>PLAY TUTORIAL
                </button>
            </div>
        </div>
    </div>
    <div id="game-screen" class="hidden min-h-screen flex flex-col justify-between">
        <header class="bg-slate-900 border-b border-slate-800 py-3 px-6 flex justify-between items-center z-50">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 bg-red-600 rounded-full border-4 border-black relative flex items-center justify-center animate-pulse">
                    <div class="w-10 h-[3px] bg-black absolute"></div>
                    <div class="w-3 h-3 bg-white border-2 border-black rounded-full z-10"></div>
                </div>
                <div>
                    <h1 class="font-mono text-xs md:text-sm tracking-wider text-yellow-400">POKÉ-UNO</h1>
                    <p class="text-[10px] text-slate-400 font-semibold tracking-widest uppercase">Simple Poke UNO</p>
                </div>
            </div>
            <div class="flex items-center gap-3 sm:gap-4">
                <button onclick="exitToMainMenu()" class="bg-slate-800 hover:bg-red-600/30 text-slate-300 hover:text-red-400 border border-slate-700 hover:border-red-500/50 w-9 h-9 rounded-full flex items-center justify-center transition" title="Exit Room / Main Menu">
                    <i class="fa-solid fa-door-open"></i>
                </button>
                <button onclick="toggleAudio()" id="sound-btn" class="bg-slate-800 hover:bg-slate-700 text-slate-300 w-9 h-9 rounded-full flex items-center justify-center transition" title="Mute / Unmute">
                    <i class="fa-solid fa-volume-high"></i>
                </button>
                <button onclick="openRulebook()" class="bg-slate-800 hover:bg-slate-700 text-slate-300 w-9 h-9 rounded-full flex items-center justify-center transition" title="Rulebook">
                    <i class="fa-solid fa-book-open"></i>
                </button>
            </div>
        </header>
        <main class="flex-1 grid grid-cols-1 lg:grid-cols-4 gap-3 p-2 sm:p-4">
            <div class="order-1 lg:order-2 lg:col-span-3 bg-slate-900/30 backdrop-blur-sm rounded-2xl sm:rounded-3xl border border-slate-800 p-3 sm:p-6 flex flex-col justify-between relative overflow-hidden">
                <div class="absolute w-[400px] h-[400px] bg-indigo-600/10 rounded-full blur-[100px] -top-20 -left-20 pointer-events-none"></div>
                <div class="absolute w-[400px] h-[400px] bg-red-600/10 rounded-full blur-[100px] -bottom-20 -right-20 pointer-events-none"></div>
                <div class="flex items-center justify-between bg-slate-950/90 border border-slate-800 rounded-xl px-3 py-1.5 mb-1 text-[9px] sm:text-[10px] font-mono z-10 shadow-sm">
                    <div class="flex items-center gap-1">
                        <span class="text-slate-400">Dir:</span>
                        <span id="mobile-direction" class="text-yellow-400 font-bold">Clockwise</span>
                    </div>
                    <div class="flex items-center gap-1">
                        <span class="text-slate-400">Wild:</span>
                        <span id="mobile-wild-badge" class="px-1.5 py-0.5 rounded bg-slate-800 text-slate-300 font-bold">None</span>
                    </div>
                    <div class="flex items-center gap-1">
                        <span class="text-slate-400">Stack:</span>
                        <span id="mobile-pending-draw" class="text-slate-400 font-bold">+0</span>
                    </div>
                    <div class="flex items-center gap-2 border-l border-slate-800 pl-2">
                        <span class="text-slate-400">Deck: <b id="deck-count" class="text-yellow-400">89</b></span>
                        <span class="text-slate-400">Grave: <b id="pile-count" class="text-slate-300">1</b></span>
                    </div>
                </div>
                <div id="opponents-container" class="flex justify-around items-center gap-2 py-1 sm:py-2 z-10 min-h-[60px] sm:min-h-[75px]">
                </div>
                <div class="flex flex-row items-center justify-center gap-2 sm:gap-8 md:gap-12 my-1 sm:my-6 z-10 w-full overflow-x-auto py-1">
                    <div onclick="drawCardFromPileClick()" id="draw-pile-deck" class="relative w-20 h-28 sm:w-32 sm:h-44 md:w-36 md:h-48 bg-slate-800 rounded-xl sm:rounded-2xl border-2 sm:border-4 border-slate-700 cursor-pointer hover:border-yellow-400 transition transform hover:scale-105 shadow-2xl flex flex-col items-center justify-center select-none active:scale-95 flex-shrink-0">
                        <div class="absolute inset-1 rounded-lg sm:rounded-xl bg-gradient-to-br from-red-600 via-red-500 to-slate-950 flex flex-col items-center justify-center border sm:border-2 border-black">
                            <div class="w-8 h-8 sm:w-16 sm:h-16 rounded-full bg-white border-2 sm:border-[6px] border-black relative flex items-center justify-center">
                                <div class="w-8 sm:w-16 h-[3px] sm:h-[6px] bg-black absolute"></div>
                                <div class="w-2.5 h-2.5 sm:w-5 sm:h-5 bg-white border-2 sm:border-4 border-black rounded-full z-10"></div>
                            </div>
                        </div>
                        <div class="absolute -bottom-1 -right-1 w-full h-full bg-slate-700 rounded-xl sm:rounded-2xl border border-slate-600 -z-10"></div>
                        <div class="absolute -bottom-2 -right-2 w-full h-full bg-slate-600 rounded-xl sm:rounded-2xl border border-slate-500 -z-20"></div>
                        <span class="absolute bottom-1 sm:bottom-2 text-[8px] sm:text-[10px] font-mono font-extrabold tracking-wider text-yellow-300 bg-slate-950/80 px-1.5 py-0.5 rounded z-20 shadow">DRAW</span>
                    </div>
                    <div class="flex flex-col items-center gap-1 sm:gap-2 flex-shrink-0">
                        <div class="text-[8px] sm:text-[10px] font-mono tracking-widest text-slate-400 uppercase">FIELD</div>
                        <div id="active-arena-pile" class="relative w-20 h-28 sm:w-32 sm:h-44 md:w-36 md:h-48 rounded-xl sm:rounded-2xl flex items-center justify-center bg-slate-950 border-2 border-dashed border-slate-800 shadow-inner">
                        </div>
                    </div>
                    <div class="flex flex-col items-center gap-1 sm:gap-2 flex-shrink-0">
                        <div class="text-[8px] sm:text-[10px] font-mono tracking-widest text-red-400 uppercase font-bold">CALL</div>
                        <button onclick="declareGotcha()" id="gotcha-btn" class="w-14 h-14 sm:w-20 sm:h-20 md:w-24 md:h-24 rounded-full bg-gradient-to-r from-red-600 to-orange-500 hover:from-red-500 hover:to-orange-400 border-2 sm:border-4 border-slate-950 font-mono text-[8px] sm:text-xs font-black tracking-wider text-white shadow-lg flex items-center justify-center text-center transition active:scale-90">
                            GOTCHA!
                        </button>
                        <button onclick="catchOpponentNoGotcha()" class="bg-slate-800 hover:bg-slate-700 border border-slate-700 rounded-lg py-0.5 px-1 sm:py-1 sm:px-1.5 text-[7px] sm:text-[10px] text-slate-300 font-semibold tracking-wide transition">
                            Catch Player!
                        </button>
                        <button id="pass-turn-btn" onclick="passTurnManual()" class="hidden bg-indigo-600 hover:bg-indigo-500 border border-indigo-400 text-white rounded-lg py-0.5 px-2 sm:py-1 sm:px-2.5 text-[7px] sm:text-[10px] font-bold tracking-wide transition animate-pulse mt-0.5">
                            PASS TURN
                        </button>
                    </div>
                </div>
                <div class="z-20">
                    <div class="flex justify-between items-center mb-2 sm:mb-3">
                        <div class="flex items-center gap-2">
                            <span id="turn-ping-dot" class="w-2.5 h-2.5 bg-green-500 rounded-full animate-ping"></span>
                            <span id="player-active-label" class="font-mono text-[10px] sm:text-xs text-green-400 uppercase font-bold">Your Hand Deck</span>
                        </div>
                        <div id="turn-indicator-badge" class="bg-yellow-500 text-slate-950 font-mono font-bold px-2.5 py-0.5 sm:px-3 sm:py-1 rounded-full text-[9px] sm:text-[10px] shadow-md">
                            YOUR TURN
                        </div>
                    </div>
                    <div id="privacy-pass-screen" class="hidden bg-slate-950/95 border border-slate-800 rounded-2xl p-6 text-center space-y-4">
                        <p class="font-mono text-sm text-yellow-400">PASS DEVICE TO NEXT PLAYER</p>
                        <p class="text-xs text-slate-400">Hand obscured for offline secret play.</p>
                        <button onclick="revealHand()" class="bg-green-600 hover:bg-green-500 text-white font-bold py-2 px-6 rounded-lg text-xs tracking-wider transition">
                            REVEAL MY HAND
                        </button>
                    </div>
                    <div id="player-hand" class="flex gap-1.5 sm:gap-2 overflow-x-auto py-1.5 sm:py-4 px-1 sm:px-2 min-h-[125px] sm:min-h-[200px] scrollbar-thin scrollbar-thumb-slate-800">
                    </div>
                </div>
            </div>
            <div class="order-2 lg:order-1 lg:col-span-1 bg-slate-900/80 backdrop-blur-md rounded-2xl p-3 sm:p-4 border border-slate-800 flex flex-col justify-between gap-3 sm:gap-4">
                <div id="game-dashboard" class="space-y-3 sm:space-y-4">
                    <div class="space-y-2">
                        <p class="text-[10px] text-slate-400 uppercase font-bold tracking-wider">Card Standings</p>
                        <div id="scoreboard-list" class="space-y-1">
                        </div>
                    </div>
                </div>
                <div class="space-y-2">
                    <div class="flex justify-between items-center">
                        <span class="text-[10px] text-slate-400 uppercase font-semibold">Match Feed</span>
                        <button onclick="clearLogs()" class="text-[10px] text-slate-500 hover:text-slate-300">Clear</button>
                    </div>
                    <div id="battle-logs" class="bg-slate-950 p-2.5 sm:p-3 rounded-xl border border-slate-800 h-24 sm:h-28 overflow-y-auto text-[11px] sm:text-xs space-y-1 font-mono">
                        <div class="text-slate-400">&gt; Poke-UNO is ready. Press Start Game!</div>
                    </div>
                </div>
            </div>
        </main>
    </div>
    <div id="rulebook-modal" class="fixed inset-0 bg-black/80 backdrop-blur-sm hidden z-50 flex items-center justify-center p-4 overflow-y-auto">
        <div class="bg-slate-900 border border-slate-800 rounded-3xl max-w-lg w-full max-h-[85vh] overflow-y-auto p-6 space-y-4">
            <div class="flex justify-between items-center border-b border-slate-800 pb-3">
                <h3 class="font-mono text-yellow-400 text-sm">RULEBOOK: Poke UNO</h3>
                <button onclick="closeRulebook()" class="text-slate-400 hover:text-slate-200"><i class="fa-solid fa-xmark text-lg"></i></button>
            </div>
            <div class="space-y-3 text-xs leading-relaxed text-slate-300">
                <p class="text-slate-400 font-bold font-mono">1. BASIC MATCHING</p>
                <p>Play cards matching the active pile by <b class="text-yellow-400">Element Type (Color)</b> or <b class="text-slate-100">Number / Action Symbol</b>.</p>
                <p class="text-slate-400 font-bold font-mono">2. THE CARD EFFECTS</p>
                <ul class="list-disc pl-5 space-y-1">
                    <li><b class="text-amber-400">Skip (Pikachu)</b>: Skips the next player's turn sequence.</li>
                    <li><b class="text-red-400">+2 Draw (Charmander/Bulbasaur)</b>: Forces next player to pick up 2 cards and skip.</li>
                    <li><b class="text-blue-400">Reverse (Squirtle)</b>: Reverses current turn rotation direction.</li>
                    <li><b class="text-purple-400">Wild (Mew)</b>: Changes the active matching element type.</li>
                    <li><b class="text-violet-400">Wild +4 (Mewtwo)</b>: Changes active element, forces next player to draw 4 cards and skip turn.</li>
                </ul>
                <p class="text-slate-400 font-bold font-mono">3. GOTCHA! DECLARATION</p>
                <p>When you have exactly <b class="text-red-400">1 card</b> remaining, you must declare <b class="text-red-500">GOTCHA!</b>. If another player clicks <b class="text-yellow-400">Catch Player</b> before you finish playing your hand, you must draw <b class="text-red-400">2 penalty cards</b>!</p>
            </div>
        </div>
    </div>
    <div id="php-modal" class="fixed inset-0 bg-black/80 backdrop-blur-sm hidden z-50 flex items-center justify-center p-4">
        <div class="bg-slate-900 border border-slate-800 rounded-3xl max-w-2xl w-full max-h-[85vh] p-6 flex flex-col justify-between gap-4">
            <div class="flex justify-between items-center border-b border-slate-800 pb-3">
                <h3 class="font-mono text-yellow-400 text-sm">PHP MULTIPLAYER SYNC CODE</h3>
                <button onclick="closePHPExporter()" class="text-slate-400 hover:text-slate-200"><i class="fa-solid fa-xmark text-lg"></i></button>
            </div>
            <p class="text-xs text-slate-400">Host this simple PHP file on your server to support live matching lobbies over the web with friends!</p>
            <div class="relative flex-1 min-h-0 bg-slate-950 rounded-xl border border-slate-800 overflow-hidden">
                <textarea id="php-code" readonly class="w-full h-full bg-transparent p-4 font-mono text-[10px] text-green-400 focus:outline-none resize-none">
<?php
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: *");
header("Content-Type: application/json");
$file = 'lobby_state.json';
if (!file_exists($file)) {
    file_put_contents($file, json_encode(['rooms' => []]));
}
$state = json_decode(file_get_contents($file), true);
$method = $_SERVER['REQUEST_METHOD'];
if ($method === 'POST') {
    $input = json_decode(file_get_contents('php://input'), true);
    $action = $input['action'] ?? '';
    $roomCode = $input['room_code'] ?? 'LOBBY';
    if ($action === 'sync') {
        if (isset($input['state'])) {
            $state['rooms'][$roomCode] = $input['state'];
            file_put_contents($file, json_encode($state));
        }
        echo json_encode($state['rooms'][$roomCode] ?? ['error' => 'Room Empty']);
        exit;
    }
} else {
    echo json_encode(['status' => 'Active', 'rooms' => array_keys($state['rooms'] ?? [])]);
}
?>
                </textarea>
                <button onclick="copyPHPScript()" class="absolute bottom-2 right-2 bg-slate-800 hover:bg-slate-700 text-xs py-1 px-3 rounded border border-slate-700 text-slate-300">
                    <i class="fa-solid fa-copy mr-1"></i>Copy Code
                </button>
            </div>
        </div>
    </div>
    <div id="wild-selector-modal" class="fixed inset-0 bg-black/90 backdrop-blur-md hidden z-50 flex items-center justify-center p-4">
        <div class="bg-slate-900 border-2 border-slate-800 rounded-3xl max-w-md w-full p-6 text-center space-y-4">
            <h3 class="font-mono text-yellow-400 text-sm">CHOOSE NEW COLOR ELEMENT</h3>
            <p class="text-xs text-slate-400">Select which card element other players must follow.</p>
            <div class="grid grid-cols-2 gap-3">
                <button id="wild-btn-Fire" onclick="selectWildType('Fire')" class="bg-red-600 text-white font-bold py-3 rounded-xl transition transform hover:scale-105 active:scale-95 text-xs font-mono shadow-md">
                    FIRE <i class="fa-solid fa-fire ml-1"></i>
                </button>
                <button id="wild-btn-Water" onclick="selectWildType('Water')" class="bg-blue-600 text-white font-bold py-3 rounded-xl transition transform hover:scale-105 active:scale-95 text-xs font-mono shadow-md">
                    WATER <i class="fa-solid fa-water ml-1"></i>
                </button>
                <button id="wild-btn-Grass" onclick="selectWildType('Grass')" class="bg-green-600 text-white font-bold py-3 rounded-xl transition transform hover:scale-105 active:scale-95 text-xs font-mono shadow-md">
                    GRASS <i class="fa-solid fa-leaf ml-1"></i>
                </button>
                <button id="wild-btn-Lightning" onclick="selectWildType('Lightning')" class="bg-yellow-500 text-slate-950 font-bold py-3 rounded-xl transition transform hover:scale-105 active:scale-95 text-xs font-mono shadow-md">
                    LIGHTNING <i class="fa-solid fa-bolt ml-1"></i>
                </button>
            </div>
        </div>
    </div>
    <div id="tutorial-overlay" class="fixed bottom-6 left-1/2 -translate-x-1/2 bg-slate-900 border-4 border-yellow-400 p-5 rounded-3xl shadow-2xl z-50 max-w-md w-11/12 hidden space-y-4">
        <div class="flex justify-between items-center border-b border-slate-800 pb-2">
            <h4 class="font-mono text-yellow-400 text-[10px] tracking-wider flex items-center gap-2">
                <i class="fa-solid fa-graduation-cap animate-bounce"></i> TRAINER ACADEMY
            </h4>
            <span id="tutorial-progress-badge" class="bg-yellow-500 text-slate-950 px-2 py-0.5 rounded text-[9px] font-bold">1 / 6</span>
        </div>
        <p id="tutorial-text" class="text-xs text-slate-200 leading-relaxed font-semibold">
            Welcome to the Trainer Academy!
        </p>
        <div class="flex justify-end gap-2" id="tutorial-buttons-container">
            <button id="tutorial-next-btn" onclick="nextTutorialStep()" class="bg-gradient-to-r from-red-600 to-yellow-500 text-white font-bold py-2 px-4 rounded-xl text-[10px] tracking-wide transition uppercase">
                Got it!
            </button>
        </div>
    </div>
    <div id="game-over-modal" class="fixed inset-0 bg-black/90 backdrop-blur-md hidden z-50 flex items-center justify-center p-4">
        <div class="bg-slate-900 border-4 border-yellow-400 rounded-3xl max-w-md w-full p-6 text-center space-y-6 shadow-2xl">
            <div class="mx-auto w-20 h-20 bg-yellow-500 rounded-full border-4 border-black relative flex items-center justify-center animate-bounce shadow-lg shadow-yellow-950/40">
                <i class="fa-solid fa-trophy text-slate-950 text-3xl"></i>
            </div>
            <div>
                <h3 class="font-mono text-yellow-400 text-sm md:text-base uppercase tracking-widest font-extrabold">BATTLE COMPLETED!</h3>
                <p id="winner-announcement" class="text-xs font-semibold text-slate-100 mt-2">Trainer cleared all cards and wins!</p>
            </div>
            <div class="bg-slate-950/80 p-4 rounded-2xl border border-slate-850 space-y-2">
                <p class="text-[10px] text-slate-400 uppercase font-bold tracking-wider mb-1">Final Card Standings</p>
                <div id="final-scoreboard" class="space-y-1">
                </div>
            </div>
            <div class="flex flex-col gap-2">
                <button onclick="restartCurrentMatch()" class="w-full bg-gradient-to-r from-red-600 to-yellow-500 hover:from-red-500 hover:to-yellow-400 text-white font-bold py-3 rounded-xl text-xs font-mono tracking-widest transition uppercase shadow-md">
                    <i class="fa-solid fa-arrows-rotate mr-2"></i>PLAY AGAIN
                </button>
                <button onclick="exitToMainMenuFromGameOver()" class="w-full bg-slate-850 hover:bg-slate-800 text-slate-300 border border-slate-750 py-2.5 rounded-xl text-xs font-mono tracking-widest transition uppercase">
                    <i class="fa-solid fa-house mr-2"></i>MAIN MENU
                </button>
            </div>
        </div>
    </div>
    <script>
        // Disable Right-Click Context Menu
        document.addEventListener('contextmenu', function (e) {
            e.preventDefault();
            return false;
        });

        // Disable Inspect / Developer Tools / View Source Shortcuts
        document.addEventListener('keydown', function (e) {
            // F12 key
            if (e.key === 'F12' || e.keyCode === 123) {
                e.preventDefault();
                return false;
            }
            // Ctrl+Shift+I / J / C (Inspect Element & Console)
            if ((e.ctrlKey || e.metaKey) && e.shiftKey && (e.key === 'I' || e.key === 'i' || e.key === 'J' || e.key === 'j' || e.key === 'C' || e.key === 'c' || e.keyCode === 73 || e.keyCode === 74 || e.keyCode === 67)) {
                e.preventDefault();
                return false;
            }
            // Ctrl+U / Cmd+U (View Source)
            if ((e.ctrlKey || e.metaKey) && (e.key === 'U' || e.key === 'u' || e.keyCode === 85)) {
                e.preventDefault();
                return false;
            }
            // Ctrl+S / Cmd+S (Save Page)
            if ((e.ctrlKey || e.metaKey) && (e.key === 'S' || e.key === 's' || e.keyCode === 83)) {
                e.preventDefault();
                return false;
            }
        });

        let audioCtx = null;
        let isAudioOn = true;
        function initAudio() {
            if (!audioCtx) {
                audioCtx = new (window.AudioContext || window.webkitAudioContext)();
            }
        }
        function playSound(type) {
            if (!isAudioOn) return;
            initAudio();
            if (audioCtx.state === 'suspended') {
                audioCtx.resume();
            }
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            const now = audioCtx.currentTime;
            if (type === 'play') {
                osc.type = 'triangle';
                osc.frequency.setValueAtTime(350, now);
                osc.frequency.exponentialRampToValueAtTime(700, now + 0.12);
                gain.gain.setValueAtTime(0.12, now);
                gain.gain.exponentialRampToValueAtTime(0.01, now + 0.12);
                osc.start(now);
                osc.stop(now + 0.12);
            } else if (type === 'draw') {
                osc.type = 'sine';
                osc.frequency.setValueAtTime(450, now);
                osc.frequency.exponentialRampToValueAtTime(250, now + 0.15);
                gain.gain.setValueAtTime(0.08, now);
                gain.gain.exponentialRampToValueAtTime(0.01, now + 0.15);
                osc.start(now);
                osc.stop(now + 0.15);
            } else if (type === 'gotcha') {
                osc.type = 'sine';
                osc.frequency.setValueAtTime(500, now);
                osc.frequency.setValueAtTime(650, now + 0.08);
                gain.gain.setValueAtTime(0.15, now);
                gain.gain.exponentialRampToValueAtTime(0.01, now + 0.25);
                osc.start(now);
                osc.stop(now + 0.25);
            } else if (type === 'action') {
                osc.type = 'square';
                osc.frequency.setValueAtTime(550, now);
                osc.frequency.setValueAtTime(350, now + 0.06);
                osc.frequency.setValueAtTime(750, now + 0.12);
                gain.gain.setValueAtTime(0.08, now);
                gain.gain.exponentialRampToValueAtTime(0.01, now + 0.22);
                osc.start(now);
                osc.stop(now + 0.22);
            } else if (type === 'win') {
                const notes = [440, 554.37, 659.25, 880];
                notes.forEach((freq, idx) => {
                    const noteOsc = audioCtx.createOscillator();
                    const noteGain = audioCtx.createGain();
                    noteOsc.connect(noteGain);
                    noteGain.connect(audioCtx.destination);
                    noteOsc.type = 'sine';
                    noteOsc.frequency.setValueAtTime(freq, now + idx * 0.08);
                    noteGain.gain.setValueAtTime(0.12, now + idx * 0.08);
                    noteGain.gain.exponentialRampToValueAtTime(0.01, now + idx * 0.08 + 0.2);
                    noteOsc.start(now + idx * 0.08);
                    noteOsc.stop(now + idx * 0.08 + 0.2);
                });
            }
        }
        function showToast(message) {
            const toast = document.getElementById('toast-notification');
            const msgEl = document.getElementById('toast-message');
            msgEl.innerText = message;
            toast.classList.remove('hidden');
            toast.offsetHeight;
            toast.style.opacity = '1';
            setTimeout(() => {
                toast.style.opacity = '0';
                setTimeout(() => {
                    toast.classList.add('hidden');
                }, 300);
            }, 3000);
        }
        function toggleAudio() {
            isAudioOn = !isAudioOn;
            const btn = document.getElementById('sound-btn');
            if (isAudioOn) {
                btn.innerHTML = '<i class="fa-solid fa-volume-high"></i>';
                btn.className = "bg-slate-800 hover:bg-slate-700 text-slate-300 w-9 h-9 rounded-full flex items-center justify-center transition";
            } else {
                btn.innerHTML = '<i class="fa-solid fa-volume-xmark"></i>';
                btn.className = "bg-red-900/40 hover:bg-red-800/40 text-red-400 w-9 h-9 rounded-full flex items-center justify-center transition border border-red-500/20";
            }
        }
        const COLORS = {
            Fire: { name: 'Charmander', hex: '#EF4444', text: 'text-red-500', bg: 'bg-red-600', hoverBg: 'hover:bg-red-500', icon: 'fa-fire' },
            Water: { name: 'Squirtle', hex: '#3B82F6', text: 'text-blue-500', bg: 'bg-blue-600', hoverBg: 'hover:bg-blue-500', icon: 'fa-water' },
            Grass: { name: 'Bulbasaur', hex: '#10B981', text: 'text-emerald-500', bg: 'bg-emerald-600', hoverBg: 'hover:bg-emerald-500', icon: 'fa-leaf' },
            Lightning: { name: 'Pikachu', hex: '#EAB308', text: 'text-yellow-500', bg: 'bg-yellow-500', hoverBg: 'hover:bg-yellow-400', icon: 'fa-bolt' }
        };
        const CARD_TYPES = {
            NUMBER: 'number',
            ACTION: 'action',
            WILD: 'wild'
        };
        let deck = [];
        let discardPile = [];
        let players = [];
        let activePlayerIndex = 0;
        let direction = 1; 
        let botCount = 3;
        let pendingDraw = 0;
        let activeWildType = null;
        let gotchaDeclared = false;
        let matchActive = false;
        let privacyScreenActive = false;
        let isOnline = false;
        let roomCode = 'ROOM1';
        let customServerUrl = '';
        let hasDrawnThisTurn = false; 
        let selectedStarter = 'Pikachu';
        let isTutorial = false;
        let tutorialStep = 0;
        function selectStarter(starter) {
            selectedStarter = starter;
            const starters = ['Pikachu', 'Charmander', 'Squirtle', 'Bulbasaur'];
            starters.forEach(s => {
                const btn = document.getElementById(`starter-${s}`);
                if (s === starter) {
                    btn.className = "w-10 h-10 rounded-full bg-slate-900 border-2 border-yellow-400 flex items-center justify-center transition transform scale-110 shadow-lg shadow-yellow-500/10";
                } else {
                    btn.className = "w-10 h-10 rounded-full bg-slate-950 border border-slate-850 hover:border-slate-700 flex items-center justify-center transition-all duration-300 opacity-60 hover:opacity-100";
                }
            });
            const label = document.getElementById('selected-starter-label');
            if (label) {
                label.innerText = `Partner: ${starter}`;
            }
            playSound('play');
        }
        function selectMenuMode(mode) {
            document.getElementById('home-game-mode').value = mode;
            const modes = ['bot', 'local', 'online'];
            modes.forEach(m => {
                const btn = document.getElementById(`mode-btn-${m}`);
                if (m === mode) {
                    btn.className = "py-1.5 rounded-lg text-[10px] font-bold transition font-mono bg-yellow-500 text-slate-950 shadow-md";
                } else {
                    btn.className = "py-1.5 rounded-lg text-[10px] font-bold transition font-mono text-slate-400 hover:text-slate-200";
                }
            });
            const botDiv = document.getElementById('home-bot-count-div');
            const onlineDiv = document.getElementById('home-online-lobby-div');
            if (mode === 'online') {
                botDiv.classList.add('hidden');
                onlineDiv.classList.remove('hidden');
            } else if (mode === 'local') {
                botDiv.classList.add('hidden');
                onlineDiv.classList.add('hidden');
            } else {
                botDiv.classList.remove('hidden');
                onlineDiv.classList.add('hidden');
            }
            playSound('play');
        }
        function toggleAdvancedServer() {
            const adv = document.getElementById('advanced-server-input');
            if (adv) {
                adv.classList.toggle('hidden');
            }
            playSound('action');
        }
        function setHomeBotCount(count) {
            botCount = count;
            for (let i = 1; i <= 3; i++) {
                const btn = document.getElementById(`home-bot-btn-${i}`);
                if (i === count) {
                    btn.className = "flex-1 py-1 px-2 rounded-lg text-[10px] font-mono bg-yellow-500 text-slate-950 border border-yellow-400 font-bold transition";
                } else {
                    btn.className = "flex-1 py-1 px-2 rounded-lg text-[10px] font-mono border border-slate-850 bg-slate-950 text-slate-400 hover:bg-slate-900 transition";
                }
            }
            playSound('play');
        }
        function enterBattleArena() {
            const mode = document.getElementById('home-game-mode').value;
            if (mode === 'online') {
                const server = document.getElementById('home-php-server-url').value;
                const code = document.getElementById('home-online-room-code').value;
                if (!server || !code) {
                    showToast("Provide server URL and lobby code!");
                    return;
                }
                customServerUrl = server;
                roomCode = code;
                isOnline = true;
                logBattle(`Connecting to server: ${server} [${code}]...`, "text-yellow-400");
                fetch(server, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ action: 'sync', room_code: code })
                })
                .then(res => res.json())
                .then(data => {
                    logBattle(`Connected! Joined room channel [${code}]. Ready.`, "text-green-400");
                    transitionToArena();
                })
                .catch(err => {
                    logBattle(`Request failed. Defaulting to Simulated Online Mode.`, "text-red-400");
                    transitionToArena();
                });
            } else {
                isOnline = false;
                transitionToArena();
            }
        }
        function transitionToArena() {
            document.getElementById('home-screen').classList.add('hidden');
            document.getElementById('game-screen').classList.remove('hidden');
            startNewGame();
        }
        function startInteractiveTutorial() {
            isTutorial = true;
            document.getElementById('home-screen').classList.add('hidden');
            document.getElementById('game-screen').classList.remove('hidden');
            document.getElementById('tutorial-overlay').classList.remove('hidden');
            logBattle("Starting interactive Trainer Tutorial...", "text-yellow-400");
            playSound('gotcha');
            deck = [
                { type: CARD_TYPES.ACTION, color: 'Grass', value: '+2', actionIcon: 'fa-plus', id: 'tutorial_draw_card' }
            ];
            for (let i = 0; i < 20; i++) {
                deck.unshift({ type: CARD_TYPES.NUMBER, color: 'Fire', value: '9', id: `tutorial_filler_${i}` });
            }
            discardPile = [
                { type: CARD_TYPES.NUMBER, color: 'Fire', value: '5', id: 'tutorial_top_card' }
            ];
            players = [
                { 
                    name: `You (${selectedStarter})`, 
                    isBot: false, 
                    hand: [
                        { type: CARD_TYPES.NUMBER, color: 'Fire', value: '3', id: 'tutorial_player_fire3' },
                        { type: CARD_TYPES.ACTION, color: 'Water', value: 'Skip', actionIcon: 'fa-ban', id: 'tutorial_player_skip' },
                        { type: CARD_TYPES.NUMBER, color: 'Lightning', value: '7', id: 'tutorial_player_lightning7' },
                        { type: CARD_TYPES.WILD, color: 'Wild', value: 'Wild', id: 'tutorial_player_wild' }
                    ] 
                },
                { 
                    name: "Brock-Bot", 
                    isBot: true, 
                    hand: [
                        { type: CARD_TYPES.NUMBER, color: 'Grass', value: '3', id: 'tutorial_bot_grass3' },
                        { type: CARD_TYPES.ACTION, color: 'Lightning', value: 'Skip', actionIcon: 'fa-ban', id: 'tutorial_bot_skip' }
                    ] 
                }
            ];
            activePlayerIndex = 0;
            direction = 1;
            pendingDraw = 0;
            activeWildType = null;
            gotchaDeclared = false;
            matchActive = true;
            hasDrawnThisTurn = false;
            tutorialStep = 1;
            showTutorialStep();
            updateUI();
        }
        function showTutorialStep() {
            const textEl = document.getElementById('tutorial-text');
            const badgeEl = document.getElementById('tutorial-progress-badge');
            const btnEl = document.getElementById('tutorial-next-btn');
            document.querySelectorAll('.tutorial-highlight').forEach(el => el.classList.remove('tutorial-highlight'));
            if (tutorialStep === 1) {
                badgeEl.innerText = "1 / 6";
                textEl.innerHTML = "Welcome, Trainer! Let's match elements. The active field starts with a <b class='text-red-500'>Fire Charmander 5</b>.<br><br>You hold a <b class='text-red-500'>Fire Charmander 3</b>. Tap on it in your hand to play it because its element matching color is correct!";
                btnEl.classList.add('hidden');
                setTimeout(() => {
                    const card = document.getElementById('tutorial_player_fire3');
                    if (card) card.closest('.poke-card-inner').classList.add('tutorial-highlight');
                }, 100);
            } 
            else if (tutorialStep === 2) {
                badgeEl.innerText = "2 / 6";
                textEl.innerHTML = "Nicely played! Now watch carefully: it is <b>Brock-Bot's</b> turn. Brock-Bot matches your number with a <b class='text-emerald-500'>Grass Bulbasaur 3</b>.";
                btnEl.classList.remove('hidden');
                btnEl.innerText = "Watch Opponent Play";
            } 
            else if (tutorialStep === 3) {
                badgeEl.innerText = "3 / 6";
                textEl.innerHTML = "You don't have any Green or 3 cards in your hand right now! Let's draw exactly one card from the pile. <br><br><b>Tap the Draw Pile Deck</b> to pick up a card.";
                btnEl.classList.add('hidden');
                setTimeout(() => {
                    const deckEl = document.getElementById('draw-pile-deck');
                    if (deckEl) deckEl.classList.add('tutorial-highlight');
                }, 100);
            } 
            else if (tutorialStep === 4) {
                badgeEl.innerText = "4 / 6";
                textEl.innerHTML = "Wow! You drew a <b class='text-emerald-500'>Grass +2 Action Card</b>! Play it now by clicking it. This forces the next player to draw 2 penalty cards and skips their turn.";
                btnEl.classList.add('hidden');
                setTimeout(() => {
                    const card = document.getElementById('tutorial_draw_card');
                    if (card) card.closest('.poke-card-inner').classList.add('tutorial-highlight');
                }, 100);
            } 
            else if (tutorialStep === 5) {
                badgeEl.innerText = "5 / 6";
                textEl.innerHTML = "Your play skipped Brock-Bot successfully! Now you have exactly <b>2 cards left</b>.<br><br>In Poké-UNO, whenever you are about to hold only 1 card, you must declare safety. <br><br>Tap the big pulsating <b>'GOTCHA!'</b> button now!";
                btnEl.classList.add('hidden');
                setTimeout(() => {
                    const gotchaEl = document.getElementById('gotcha-btn');
                    if (gotchaEl) gotchaEl.classList.add('tutorial-highlight');
                }, 100);
            } 
            else if (tutorialStep === 6) {
                badgeEl.innerText = "6 / 6";
                textEl.innerHTML = "Excellent! Safety declared successfully. Now play your <b class='text-purple-400'>Wild Card</b> to change the element to whatever color suits you!";
                btnEl.classList.add('hidden');
                setTimeout(() => {
                    const card = document.getElementById('tutorial_player_wild');
                    if (card) card.closest('.poke-card-inner').classList.add('tutorial-highlight');
                }, 100);
            } 
            else if (tutorialStep === 7) {
                badgeEl.innerText = "Complete!";
                textEl.innerHTML = "Fantastic job, Trainer! You changed the element to Water and now have only 1 Water card left. You are guaranteed to win next turn! <br><br>You have finished the academy training successfully.";
                btnEl.classList.remove('hidden');
                btnEl.innerText = "FINISH ACADEMY";
            }
        }
        function nextTutorialStep() {
            if (tutorialStep === 2) {
                const bot = players[1];
                const card = bot.hand.find(c => c.id === 'tutorial_bot_grass3');
                bot.hand = bot.hand.filter(c => c.id !== 'tutorial_bot_grass3');
                discardPile.push(card);
                logBattle(`${bot.name} plays <span class="text-emerald-500">Grass</span> 3!`, "text-red-400");
                playSound('play');
                tutorialStep = 3;
                showTutorialStep();
                updateUI();
            } 
            else if (tutorialStep === 7) {
                isTutorial = false;
                document.getElementById('tutorial-overlay').classList.add('hidden');
                exitToMainMenu();
            }
        }
        function exitToMainMenu() {
            if (isOnlineActive && onlineRoomCode && onlinePlayerId) {
                fetch('index.php?api=leave_room', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        room_code: onlineRoomCode,
                        player_id: onlinePlayerId
                    })
                }).catch(err => {});
            }
            if (onlinePollTimer) {
                clearInterval(onlinePollTimer);
                onlinePollTimer = null;
            }
            isOnlineActive = false;
            onlineRoomCode = null;
            onlinePlayerId = null;
            matchActive = false;
            isTutorial = false;
            document.getElementById('tutorial-overlay').classList.add('hidden');
            document.getElementById('game-screen').classList.add('hidden');
            document.getElementById('home-screen').classList.remove('hidden');
            playSound('action');
            showToast("Exited room and returned to main menu.");
        }
        function logBattle(message, colorClass = "text-slate-300") {
            const consoleBox = document.getElementById('battle-logs');
            const logItem = document.createElement('div');
            logItem.className = colorClass;
            logItem.innerHTML = `&gt; ${message}`;
            consoleBox.appendChild(logItem);
            consoleBox.scrollTop = consoleBox.scrollHeight;
        }
        function buildDeck() {
            let newDeck = [];
            Object.keys(COLORS).forEach(color => {
                for (let i = 1; i <= 9; i++) {
                    newDeck.push({ type: CARD_TYPES.NUMBER, color: color, value: i.toString(), id: `${color}_${i}_a` });
                    newDeck.push({ type: CARD_TYPES.NUMBER, color: color, value: i.toString(), id: `${color}_${i}_b` });
                }
                const actions = [
                    { value: 'Skip', icon: 'fa-ban' },
                    { value: 'Reverse', icon: 'fa-right-left' },
                    { value: '+2', icon: 'fa-plus' }
                ];
                actions.forEach(act => {
                    newDeck.push({ type: CARD_TYPES.ACTION, color: color, value: act.value, actionIcon: act.icon, id: `${color}_${act.value}_a` });
                    newDeck.push({ type: CARD_TYPES.ACTION, color: color, value: act.value, actionIcon: act.icon, id: `${color}_${act.value}_b` });
                });
            });
            for (let i = 0; i < 4; i++) {
                newDeck.push({ type: CARD_TYPES.WILD, color: 'Wild', value: 'Wild', id: `wild_${i}` });
                newDeck.push({ type: CARD_TYPES.WILD, color: 'Wild', value: 'Wild +4', id: `wild_4_${i}` });
            }
            newDeck.sort(() => Math.random() - 0.5);
            return newDeck;
        }
        function startNewGame() {
            logBattle("Shuffling Deck... Let's Battle!", "text-yellow-400");
            playSound('gotcha');
            deck = buildDeck();
            discardPile = [];
            players = [];
            activePlayerIndex = 0;
            direction = 1;
            pendingDraw = 0;
            activeWildType = null;
            gotchaDeclared = false;
            matchActive = true;
            hasDrawnThisTurn = false;
            const mode = document.getElementById('home-game-mode').value;
            if (mode === 'bot') {
                players.push({ name: `You (${selectedStarter})`, isBot: false, hand: [] });
                const botNames = ["Brock-Bot", "Misty-Bot", "Gary-Bot"];
                for (let i = 0; i < botCount; i++) {
                    players.push({ name: botNames[i], isBot: true, hand: [] });
                }
            } else if (mode === 'local') {
                players.push({ name: `Player 1 (${selectedStarter})`, isBot: false, hand: [] });
                players.push({ name: "Player 2", isBot: false, hand: [] });
            } else {
                players.push({ name: `Local Trainer (${selectedStarter})`, isBot: false, hand: [] });
                players.push({ name: "Challenger Blue", isBot: false, hand: [] });
            }
            players.forEach(p => {
                for (let i = 0; i < 7; i++) {
                    p.hand.push(deck.pop());
                }
            });
            let initialCard = deck.pop();
            while (initialCard.type === CARD_TYPES.WILD || initialCard.type === CARD_TYPES.ACTION) {
                deck.unshift(initialCard);
                initialCard = deck.pop();
            }
            discardPile.push(initialCard);
            logBattle(`Active Arena starts with: <b class="${COLORS[initialCard.color].text}">${initialCard.color} ${initialCard.value}</b>`);
            updateUI();
            checkAndRunTurns();
        }
        function checkCardPlayable(card) {
            const topCard = discardPile[discardPile.length - 1];
            if (isTutorial) {
                if (tutorialStep === 1) return card.id === 'tutorial_player_fire3';
                if (tutorialStep === 4) return card.id === 'tutorial_draw_card';
                if (tutorialStep === 6) return card.id === 'tutorial_player_wild';
                return false;
            }
            if (pendingDraw > 0) {
                if (card.value === '+2' || card.value === 'Wild +4') {
                    return true;
                }
                return false;
            }
            if (card.type === CARD_TYPES.WILD) {
                return true;
            }
            if (activeWildType) {
                return card.color === activeWildType;
            }
            return card.color === topCard.color || card.value === topCard.value;
        }
        function checkAndRunTurns() {
            if (!matchActive) return;
            const activePlayer = players[activePlayerIndex];
            const indicator = document.getElementById('turn-indicator-badge');
            indicator.innerText = `${activePlayer.name.toUpperCase()}'S TURN`;
            const pingDot = document.getElementById('turn-ping-dot');
            if (activePlayer.isBot) {
                indicator.className = "bg-red-500 text-slate-100 font-mono font-bold px-3 py-1 rounded-full text-[10px] shadow-md";
                pingDot.className = "w-2.5 h-2.5 bg-red-500 rounded-full animate-ping";
                document.getElementById('player-hand').style.opacity = "1";
                if (isTutorial) {
                    return;
                }
                setTimeout(() => runBotTurn(activePlayer), 1200);
            } else {
                indicator.className = "bg-green-500 text-slate-950 font-mono font-bold px-3 py-1 rounded-full text-[10px] shadow-md animate-pulse";
                pingDot.className = "w-2.5 h-2.5 bg-green-500 rounded-full animate-ping";
                document.getElementById('player-hand').style.opacity = "1";
                const mode = document.getElementById('home-game-mode').value;
                if (mode === 'local' && !privacyScreenActive) {
                    showPrivacyTransition();
                }
            }
            if (!activePlayer.isBot) {
                hasDrawnThisTurn = false;
            }
            updateUI();
        }
        function showPrivacyTransition() {
            privacyScreenActive = true;
            document.getElementById('player-hand').classList.add('hidden');
            document.getElementById('privacy-pass-screen').classList.remove('hidden');
            logBattle(`Hand hidden. Pass the device to ${players[activePlayerIndex].name}.`, "text-indigo-400");
        }
        function revealHand() {
            privacyScreenActive = false;
            document.getElementById('player-hand').classList.remove('hidden');
            document.getElementById('privacy-pass-screen').classList.add('hidden');
            updateUI();
        }
        function runBotTurn(bot) {
            if (!matchActive) return;
            if (pendingDraw > 0) {
                let stackable = bot.hand.filter(c => c.value === '+2' || c.value === 'Wild +4');
                if (stackable.length > 0) {
                    const chosenCard = stackable[0];
                    bot.hand = bot.hand.filter(c => c.id !== chosenCard.id);
                    discardPile.push(chosenCard);
                    const cObj = COLORS[chosenCard.color];
                    const colorStr = cObj ? `<span class="${cObj.text}">${chosenCard.color}</span>` : `<span class="text-purple-400">${chosenCard.color}</span>`;
                    logBattle(`⚡ ${bot.name} STACKS ${colorStr} ${chosenCard.value}!`, "text-red-500 font-bold");
                    playSound('play');
                    if (chosenCard.type === CARD_TYPES.WILD) {
                        const typeCounts = { Fire: 0, Water: 0, Grass: 0, Lightning: 0 };
                        bot.hand.forEach(c => {
                            if (typeCounts[c.color] !== undefined) typeCounts[c.color]++;
                        });
                        let bestColor = 'Fire';
                        let maxCount = -1;
                        for (let c in typeCounts) {
                            if (typeCounts[c] > maxCount) {
                                maxCount = typeCounts[c];
                                bestColor = c;
                            }
                        }
                        activeWildType = bestColor;
                        logBattle(`${bot.name} declared the element is: <b class="${COLORS[activeWildType].text}">${activeWildType}</b>`, "text-purple-400");
                    }
                    const skipExtra = applyCardEffects(chosenCard);
                    checkGameOver();
                    if (matchActive) advanceTurn(skipExtra);
                    updateUI();
                    return;
                } else {
                    logBattle(`⚡ ${bot.name} takes penalty and draws ${pendingDraw} cards!`, "text-red-400 font-bold");
                    for (let i = 0; i < pendingDraw; i++) {
                        if (deck.length === 0) reshuffleDeck();
                        if (deck.length > 0) bot.hand.push(deck.pop());
                    }
                    pendingDraw = 0;
                    playSound('draw');
                    advanceTurn(0);
                    updateUI();
                    return;
                }
            }
            let playableCards = bot.hand.filter(c => checkCardPlayable(c));
            if (playableCards.length > 0) {
                playableCards.sort((a, b) => (b.type !== CARD_TYPES.NUMBER) - (a.type !== CARD_TYPES.NUMBER));
                const chosenCard = playableCards[0];
                bot.hand = bot.hand.filter(c => c.id !== chosenCard.id);
                discardPile.push(chosenCard);
                const cObj = COLORS[chosenCard.color];
                const colorStr = cObj ? `<span class="${cObj.text}">${chosenCard.color}</span>` : `<span class="text-purple-400">${chosenCard.color}</span>`;
                logBattle(`${bot.name} plays ${colorStr} ${chosenCard.value}!`, "text-red-400");
                playSound('play');
                if (chosenCard.type === CARD_TYPES.WILD) {
                    const typeCounts = { Fire: 0, Water: 0, Grass: 0, Lightning: 0 };
                    bot.hand.forEach(c => {
                        if (typeCounts[c.color] !== undefined) typeCounts[c.color]++;
                    });
                    let bestColor = 'Fire';
                    let maxCount = -1;
                    for (let c in typeCounts) {
                        if (typeCounts[c] > maxCount) {
                            maxCount = typeCounts[c];
                            bestColor = c;
                        }
                    }
                    activeWildType = bestColor;
                    logBattle(`${bot.name} declared the new element is: <b class="${COLORS[activeWildType].text}">${activeWildType}</b>`, "text-purple-400");
                } else {
                    activeWildType = null;
                }
                if (bot.hand.length === 1) {
                    if (Math.random() > 0.2) { 
                        bot.gotchaDeclared = true;
                        gotchaDeclared = true;
                        logBattle(`🚨 ${bot.name} shouts: "GOTCHA!"`, "text-yellow-400 font-bold");
                        playSound('gotcha');
                    } else {
                        bot.gotchaDeclared = false;
                        gotchaDeclared = false;
                        logBattle(`🚨 ${bot.name} has only 1 card remaining but forgot to shout "GOTCHA!"!`, "text-red-500 animate-pulse font-bold");
                    }
                }
                const skipExtra = applyCardEffects(chosenCard);
                checkGameOver();
                if (matchActive) {
                    advanceTurn(skipExtra);
                }
            } else {
                if (deck.length === 0) {
                    reshuffleDeck();
                }
                if (deck.length > 0) {
                    const card = deck.pop();
                    bot.hand.push(card);
                    logBattle(`${bot.name} draws a card.`);
                    playSound('draw');
                    if (checkCardPlayable(card)) {
                        bot.hand = bot.hand.filter(c => c.id !== card.id);
                        discardPile.push(card);
                        const cObj = COLORS[card.color];
                        const colorStr = cObj ? `<span class="${cObj.text}">${card.color}</span>` : `<span class="text-purple-400">${card.color}</span>`;
                        logBattle(`${bot.name} immediately plays drawn ${colorStr} ${card.value}!`, "text-red-400");
                        playSound('play');
                        if (bot.hand.length === 1) {
                            bot.gotchaDeclared = true;
                            gotchaDeclared = true; 
                        }
                        const skipExtra = applyCardEffects(card);
                        checkGameOver();
                        if (matchActive) {
                            advanceTurn(skipExtra);
                            updateUI();
                            return;
                        }
                    }
                } else {
                    logBattle("Draw pile is empty!", "text-yellow-500");
                }
                if (matchActive) {
                    advanceTurn(0);
                }
            }
            updateUI();
        }
        function applyCardEffects(card) {
            if (card.value === '+2') {
                pendingDraw += 2;
                logBattle("Draw Stack Penalty: +2 cards pending!", "text-red-400");
                return 0;
            } else if (card.value === 'Wild +4') {
                pendingDraw += 4;
                logBattle("Draw Stack Penalty: +4 cards pending!", "text-red-500 font-bold");
                return 0;
            } else if (card.value === 'Skip') {
                logBattle("Next player was paralyzed! Turn skipped.", "text-yellow-400");
                return 1;
            } else if (card.value === 'Reverse') {
                direction *= -1;
                if (players.length === 2) {
                    logBattle("2-Player Reverse! Turn loops back to you.", "text-indigo-400 font-bold");
                    return 1;
                } else {
                    logBattle(`Turn rotation sequence reversed! Now moving ${direction === 1 ? 'Clockwise' : 'Counter-Clockwise'}.`, "text-indigo-400");
                    return 0;
                }
            }
            return 0;
        }
        let matchRankings = [];
        function getNextActivePlayerIndex(fromIdx, stepsCount = 1) {
            let curr = fromIdx;
            if (players.length === 0) return fromIdx;
            for (let s = 0; s < stepsCount; s++) {
                let attempts = 0;
                do {
                    curr = (curr + direction + players.length * 100) % players.length;
                    attempts++;
                } while (players[curr].hand.length === 0 && attempts < players.length);
            }
            return curr;
        }
        function advanceTurn(skipExtra = 0) {
            const steps = 1 + skipExtra;
            activePlayerIndex = getNextActivePlayerIndex(activePlayerIndex, steps);
            checkAndRunTurns();
        }
        function reshuffleDeck() {
            if (discardPile.length <= 1) {
                logBattle("--- Grave pile has no extra cards to reshuffle ---", "text-slate-500");
                return;
            }
            const top = discardPile.pop();
            deck = [...discardPile].sort(() => Math.random() - 0.5);
            discardPile = [top];
            logBattle("--- Grave pile reshuffled back into Draw Pile ---", "text-slate-500");
        }
        let pendingSkipFromWild = 0;
        function playerPlayCard(cardId) {
            if (!matchActive) return;
            const activePlayer = players[activePlayerIndex];
            if (activePlayer.isBot) {
                logBattle("Please wait for your turn!", "text-yellow-500");
                return;
            }
            const card = activePlayer.hand.find(c => c.id === cardId);
            if (!card) return;
            if (isTutorial) {
                if (tutorialStep === 1 && cardId !== 'tutorial_player_fire3') {
                    logBattle("Follow the guide! Play the Fire Charmander 3 highlighted card.", "text-yellow-500");
                    return;
                }
                if (tutorialStep === 4 && cardId !== 'tutorial_draw_card') {
                    logBattle("Play your newly drawn Grass +2 card!", "text-yellow-500");
                    return;
                }
                if (tutorialStep === 6 && cardId !== 'tutorial_player_wild') {
                    logBattle("Click on your Wild Card to change the element!", "text-yellow-500");
                    return;
                }
            }
            if (!checkCardPlayable(card)) {
                logBattle("That element color or value doesn't match the active field!", "text-red-400");
                return;
            }
            if (isOnlineActive) {
                if (card.type === CARD_TYPES.WILD) {
                    pendingOnlineWildCardId = cardId;
                    document.getElementById('wild-selector-modal').classList.remove('hidden');
                    return;
                }
                playerPlayCardOnline(cardId);
                return;
            }
            if (activePlayer.hand.length === 2 && !gotchaDeclared) {
                setTimeout(() => {
                    if (matchActive && activePlayer.hand.length === 1 && !gotchaDeclared) {
                        logBattle(`⚠️ You forgot to declare GOTCHA! Others can catch you!`, "text-red-400 animate-pulse font-bold");
                    }
                }, 1000);
            }
            activePlayer.hand = activePlayer.hand.filter(c => c.id !== cardId);
            discardPile.push(card);
            const cObj = COLORS[card.color];
            const colorStr = cObj ? `<span class="${cObj.text}">${card.color}</span>` : `<span class="text-purple-400">${card.color}</span>`;
            logBattle(`You played ${colorStr} ${card.value}!`, "text-green-400");
            playSound('play');
            hasDrawnThisTurn = false; 
            if (card.type === CARD_TYPES.WILD) {
                document.getElementById('wild-selector-modal').classList.remove('hidden');
                if (isTutorial) {
                    document.getElementById('wild-btn-Fire').style.display = 'none';
                    document.getElementById('wild-btn-Grass').style.display = 'none';
                    document.getElementById('wild-btn-Lightning').style.display = 'none';
                } else {
                    document.getElementById('wild-btn-Fire').style.display = 'block';
                    document.getElementById('wild-btn-Grass').style.display = 'block';
                    document.getElementById('wild-btn-Lightning').style.display = 'block';
                }
                pendingSkipFromWild = applyCardEffects(card);
                checkGameOver();
                return; 
            }
            activeWildType = null;
            const skipExtra = applyCardEffects(card);
            checkGameOver();
            if (isTutorial) {
                if (tutorialStep === 1) {
                    tutorialStep = 2;
                    showTutorialStep();
                } else if (tutorialStep === 4) {
                    logBattle("Brock-Bot drew +2 cards and its turn was skipped!", "text-yellow-400");
                    players[1].hand.push({ type: CARD_TYPES.NUMBER, color: 'Fire', value: '4', id: 'tut_p_f4_a' });
                    players[1].hand.push({ type: CARD_TYPES.NUMBER, color: 'Water', value: '6', id: 'tut_p_f4_b' });
                    tutorialStep = 5;
                    showTutorialStep();
                }
                updateUI();
                return;
            }
            if (matchActive) {
                advanceTurn(skipExtra);
            }
            updateUI();
        }
        let pendingOnlineWildCardId = null;
        function selectWildType(type) {
            activeWildType = type;
            document.getElementById('wild-selector-modal').classList.add('hidden');
            if (isOnlineActive && pendingOnlineWildCardId) {
                playerPlayCardOnline(pendingOnlineWildCardId, type);
                pendingOnlineWildCardId = null;
                return;
            }
            logBattle(`You changed the active field type to: <b class="${COLORS[activeWildType].text}">${activeWildType}</b>`, "text-purple-400");
            if (isTutorial && tutorialStep === 6) {
                tutorialStep = 7;
                showTutorialStep();
                updateUI();
                return;
            }
            if (matchActive) {
                advanceTurn(pendingSkipFromWild);
                pendingSkipFromWild = 0;
            }
            updateUI();
        }
        function drawCardFromPileClick() {
            if (!matchActive) return;
            if (isOnlineActive) {
                playerDrawCardOnline();
                return;
            }
            const activePlayer = players[activePlayerIndex];
            if (activePlayer.isBot) {
                logBattle("Wait for your turn to draw!", "text-yellow-400");
                return;
            }
            if (isTutorial) {
                if (tutorialStep === 3) {
                    const card = deck.pop(); 
                    activePlayer.hand.push(card);
                    logBattle(`You drew: Grass +2!`, "text-slate-400");
                    playSound('draw');
                    tutorialStep = 4;
                    showTutorialStep();
                    updateUI();
                } else {
                    logBattle("You don't need to draw a card right now!", "text-yellow-400");
                }
                return;
            }
            if (hasDrawnThisTurn) {
                logBattle("You already drew a card this turn! Choose a card or click 'PASS TURN'.", "text-yellow-500");
                return;
            }
            if (deck.length === 0) {
                reshuffleDeck();
            }
            if (pendingDraw > 0) {
                logBattle(`Draw Penalty Stack triggered! Drawing ${pendingDraw} cards.`, "text-red-400");
                for (let i = 0; i < pendingDraw; i++) {
                    if (deck.length === 0) reshuffleDeck();
                    activePlayer.hand.push(deck.pop());
                }
                pendingDraw = 0;
                playSound('draw');
                hasDrawnThisTurn = true;
                advanceTurn();
                updateUI();
                return;
            }
            const card = deck.pop();
            activePlayer.hand.push(card);
            logBattle(`You drew a card from the deck.`, "text-slate-400");
            playSound('draw');
            hasDrawnThisTurn = true;
            if (!checkCardPlayable(card)) {
                logBattle("No playable cards. Turn passes automatically.", "text-slate-500");
                setTimeout(() => {
                    hasDrawnThisTurn = false;
                    advanceTurn();
                }, 1200);
            } else {
                logBattle("Drawn card is playable! Tap to play or click 'PASS TURN' below.", "text-green-400");
            }
            updateUI();
        }
        function passTurnManual() {
            if (!matchActive) return;
            const activePlayer = players[activePlayerIndex];
            if (activePlayer.isBot) return;
            if (!hasDrawnThisTurn) {
                logBattle("You must draw a card first before passing your turn!", "text-yellow-500");
                return;
            }
            logBattle("You passed your turn.", "text-slate-400");
            hasDrawnThisTurn = false;
            advanceTurn();
        }
        function declareGotcha() {
            const activePlayer = players[activePlayerIndex];
            if (activePlayer.isBot) return;
            if (isTutorial) {
                if (tutorialStep === 5) {
                    gotchaDeclared = true;
                    logBattle(`🎉 You called GOTCHA! Hand safe!`, "text-green-400 font-bold");
                    playSound('gotcha');
                    const btn = document.getElementById('gotcha-btn');
                    btn.classList.add('glow-btn');
                    setTimeout(() => btn.classList.remove('glow-btn'), 2000);
                    tutorialStep = 6;
                    showTutorialStep();
                    updateUI();
                } else {
                    logBattle("No need to click GOTCHA! right now.", "text-slate-400");
                }
                return;
            }
            if (activePlayer.hand.length <= 2) {
                gotchaDeclared = true;
                logBattle(`🎉 You called GOTCHA! Hand safe!`, "text-green-400 font-bold");
                playSound('gotcha');
                const btn = document.getElementById('gotcha-btn');
                btn.classList.add('glow-btn');
                setTimeout(() => btn.classList.remove('glow-btn'), 2000);
            } else {
                logBattle("You can only declare GOTCHA when down to 1 or 2 cards!", "text-slate-400");
            }
        }
        function catchOpponentNoGotcha() {
            let caughtAny = false;
            players.forEach(p => {
                if (p.hand.length === 1 && !gotchaDeclared) {
                    logBattle(`🎯 CAUGHT! ${p.name} did not declare GOTCHA! Drawing 2 penalty cards.`, "text-yellow-400 font-bold");
                    playSound('action');
                    for (let i = 0; i < 2; i++) {
                        if (deck.length === 0) reshuffleDeck();
                        p.hand.push(deck.pop());
                    }
                    caughtAny = true;
                    gotchaDeclared = true; 
                }
            });
            if (!caughtAny) {
                logBattle("No players can be caught right now.", "text-slate-400");
            } else {
                updateUI();
            }
        }
        function checkGameOver() {
            if (!matchActive) return;
            players.forEach(p => {
                if (p.hand.length === 0 && !matchRankings.includes(p.id)) {
                    matchRankings.push(p.id);
                    const rankPos = matchRankings.length;
                    const ordinals = ["1st", "2nd", "3rd", "4th"];
                    const icons = ["🏆", "🥈", "🥉", "🏅"];
                    const ordStr = ordinals[rankPos - 1] || `${rankPos}th`;
                    const iconStr = icons[rankPos - 1] || "🏅";
                    logBattle(`${iconStr} AUTO-WIN DECLARATION: ${p.name} cleared all cards and claimed ${ordStr} Place!`, "text-yellow-400 font-bold font-mono text-xs");
                    playSound('win');
                    showToast(`${iconStr} AUTO WIN: ${p.name} finished ${ordStr} Place!`);
                }
            });
            const activePlayers = players.filter(p => p.hand.length > 0);
            if (activePlayers.length <= 1) {
                if (activePlayers.length === 1) {
                    const lastP = activePlayers[0];
                    if (!matchRankings.includes(lastP.id)) {
                        matchRankings.push(lastP.id);
                        const rankPos = matchRankings.length;
                        const ordinals = ["1st", "2nd", "3rd", "4th"];
                        const ordStr = ordinals[rankPos - 1] || `${rankPos}th`;
                        logBattle(`🏅 ${lastP.name} takes ${ordStr} Place with ${lastP.hand.length} card(s) left.`, "text-slate-400 font-mono");
                    }
                }
                matchActive = false;
                logBattle(`🎮 MATCH COMPLETED! All placements decided!`, "text-yellow-400 font-bold font-mono text-sm");
                setTimeout(() => {
                    const modal = document.getElementById('game-over-modal');
                    const winnerText = document.getElementById('winner-announcement');
                    const finalScoreboard = document.getElementById('final-scoreboard');
                    const firstPlacePlayer = players.find(p => p.id === matchRankings[0]);
                    const winnerName = firstPlacePlayer ? firstPlacePlayer.name : (players[0] ? players[0].name : "Winner");
                    winnerText.innerHTML = `<span class="text-yellow-400 font-extrabold uppercase font-mono tracking-wide">${winnerName}</span> took 1st Place!`;
                    finalScoreboard.innerHTML = "";
                    matchRankings.forEach((pid, idx) => {
                        const player = players.find(p => p.id === pid);
                        if (!player) return;
                        const ordinals = ["1st Place 🏆", "2nd Place 🥈", "3rd Place 🥉", "4th Place 🏅"];
                        const rankBadge = ordinals[idx] || `${idx + 1}th Place`;
                        const isWinner = idx === 0;
                        const item = document.createElement('div');
                        item.className = `flex justify-between items-center text-xs p-2.5 rounded-xl ${isWinner ? 'bg-yellow-500/10 border border-yellow-500 text-yellow-400 font-bold' : 'bg-slate-900 border border-slate-800 text-slate-300'}`;
                        item.innerHTML = `
                            <div class="flex items-center gap-2">
                                <span class="font-mono font-bold text-yellow-400">${rankBadge}</span>
                                <span class="font-mono">${player.name}</span>
                            </div>
                            <span class="font-mono text-[10px] text-slate-400">${player.hand.length === 0 ? 'Cleared Hand' : player.hand.length + ' cards left'}</span>
                        `;
                        finalScoreboard.appendChild(item);
                    });
                    modal.classList.remove('hidden');
                }, 800);
            }
        }
        function restartCurrentMatch() {
            document.getElementById('game-over-modal').classList.add('hidden');
            startNewGame();
        }
        function exitToMainMenuFromGameOver() {
            document.getElementById('game-over-modal').classList.add('hidden');
            exitToMainMenu();
        }
        function clearLogs() {
            document.getElementById('battle-logs').innerHTML = "";
        }
        function updateUI() {
            document.getElementById('deck-count').innerText = deck.length;
            document.getElementById('pile-count').innerText = discardPile.length;
            const passBtn = document.getElementById('pass-turn-btn');
            const activePlayer = players[activePlayerIndex];
            if (matchActive && activePlayer && !activePlayer.isBot && hasDrawnThisTurn) {
                passBtn.classList.remove('hidden');
            } else {
                passBtn.classList.add('hidden');
            }
            if (isTutorial) {
                passBtn.classList.add('hidden');
            }
            const directionLabel = document.getElementById('play-direction');
            if (directionLabel) {
                if (direction === 1) {
                    directionLabel.innerHTML = '<i class="fa-solid fa-arrow-rotate-right mr-1"></i>Clockwise';
                    directionLabel.className = "font-bold text-yellow-400 text-xs";
                } else {
                    directionLabel.innerHTML = '<i class="fa-solid fa-arrow-rotate-left mr-1"></i>Counter-Clockwise';
                    directionLabel.className = "font-bold text-indigo-400 text-xs";
                }
            }
            const wildBadge = document.getElementById('wild-color-badge');
            if (wildBadge) {
                if (activeWildType) {
                    wildBadge.innerText = activeWildType.toUpperCase();
                    wildBadge.className = `font-bold px-2 py-0.5 rounded text-[10px] ${COLORS[activeWildType].bg} text-white border border-white/20`;
                } else {
                    wildBadge.innerText = 'NONE';
                    wildBadge.className = "font-bold px-2 py-0.5 rounded text-[10px] bg-slate-800 text-slate-500";
                }
            }
            const pendingLabel = document.getElementById('pending-draw');
            if (pendingLabel) {
                pendingLabel.innerText = `+${pendingDraw} Cards`;
                if (pendingDraw > 0) {
                    pendingLabel.className = "font-bold text-red-500 text-xs animate-bounce";
                } else {
                    pendingLabel.className = "font-bold text-slate-500 text-xs";
                }
            }
            const mobileDir = document.getElementById('mobile-direction');
            if (mobileDir) {
                mobileDir.innerText = direction === 1 ? 'Clockwise' : 'C-Clockwise';
                mobileDir.className = direction === 1 ? 'text-yellow-400 font-bold' : 'text-indigo-400 font-bold';
            }
            const mobileWild = document.getElementById('mobile-wild-badge');
            if (mobileWild) {
                if (activeWildType) {
                    mobileWild.innerText = activeWildType.toUpperCase();
                    mobileWild.className = `px-1.5 py-0.5 rounded ${COLORS[activeWildType].bg} text-white font-bold`;
                } else {
                    mobileWild.innerText = 'NONE';
                    mobileWild.className = 'px-1.5 py-0.5 rounded bg-slate-800 text-slate-500 font-bold';
                }
            }
            const mobilePending = document.getElementById('mobile-pending-draw');
            if (mobilePending) {
                mobilePending.innerText = `+${pendingDraw}`;
                mobilePending.className = pendingDraw > 0 ? 'text-red-500 font-bold animate-bounce' : 'text-slate-400 font-bold';
            }
            const activeField = document.getElementById('active-arena-pile');
            activeField.innerHTML = "";
            if (discardPile.length > 0) {
                const topCard = discardPile[discardPile.length - 1];
                activeField.appendChild(createCardDOM(topCard, false));
            }
            if (isTutorial && tutorialStep === 1) {
                const activeCardDom = activeField.querySelector('.poke-card-inner');
                if (activeCardDom) activeCardDom.classList.add('border-yellow-400', 'scale-105');
            }
            const scoreboard = document.getElementById('scoreboard-list');
            scoreboard.innerHTML = "";
            players.forEach((p, idx) => {
                const row = document.createElement('div');
                const isCurrent = idx === activePlayerIndex;
                row.className = `flex justify-between items-center text-xs p-2 rounded-lg ${isCurrent ? 'bg-slate-800 border border-yellow-500/40 text-yellow-400' : 'bg-slate-950/40 text-slate-400'}`;
                row.innerHTML = `
                    <div class="flex items-center gap-2 font-mono">
                        <span class="text-[10px] text-slate-500">P${idx+1}</span>
                        <span class="truncate max-w-[100px] font-semibold">${p.name}</span>
                    </div>
                    <div class="flex items-center gap-2">
                        <span class="bg-slate-900 border border-slate-800 px-2 py-0.5 rounded text-slate-300 font-mono text-[10px]">${p.hand.length} Cards</span>
                        ${isCurrent ? '<i class="fa-solid fa-play text-[10px] animate-ping"></i>' : ''}
                    </div>
                `;
                scoreboard.appendChild(row);
            });
            const opponentsZone = document.getElementById('opponents-container');
            opponentsZone.innerHTML = "";
            players.forEach((p, idx) => {
                if (idx === activePlayerIndex && p.isBot) {
                    const statements = ["Watch this play!", "Think you can match this?", "My element is superior!", "Gotcha incoming!", "No match for you?"];
                    const randomPhrase = statements[Math.floor(Math.random() * statements.length)];
                    const bubble = document.createElement('div');
                    bubble.className = "bg-slate-900 border border-slate-800 rounded-xl p-2 text-xs text-yellow-400 max-w-[150px] font-mono text-center absolute -top-16 left-1/2 transform -translate-x-1/2 z-30 shadow-lg animate-bounce";
                    bubble.innerText = `🤖 ${p.name}: "${randomPhrase}"`;
                    opponentsZone.appendChild(bubble);
                }
                if (idx !== 0 || document.getElementById('home-game-mode').value === 'local') {
                    const oCard = document.createElement('div');
                    const isActive = idx === activePlayerIndex;
                    oCard.className = `flex flex-col items-center p-2 rounded-xl transition ${isActive ? 'bg-slate-800 border-2 border-red-500 scale-105' : 'bg-slate-900/60 border border-slate-800'}`;
                    oCard.innerHTML = `
                        <div class="text-[10px] font-mono text-slate-300">${p.name}</div>
                        <div class="flex gap-1 mt-1">
                            ${Array.from({length: Math.min(p.hand.length, 4)}).map(() => `
                                <div class="w-4 h-6 bg-red-600 rounded border border-black shadow"></div>
                            `).join('')}
                            ${p.hand.length > 4 ? `<span class="text-xs text-slate-400 font-bold self-center">+${p.hand.length - 4}</span>` : ''}
                        </div>
                    `;
                    opponentsZone.appendChild(oCard);
                }
            });
            const handContainer = document.getElementById('player-hand');
            handContainer.innerHTML = "";
            if (players.length > 0 && !privacyScreenActive) {
                const mode = document.getElementById('home-game-mode').value;
                const humanPlayer = (mode === 'bot') ? (players.find(p => !p.isBot) || players[0]) : players[activePlayerIndex];
                humanPlayer.hand.forEach(c => {
                    const cardDom = createCardDOM(c, true, true);
                    handContainer.appendChild(cardDom);
                });
            }
        }
        let draggedCardId = null;
        let touchDraggedCardId = null;
        function handleDragStart(e, cardId) {
            draggedCardId = cardId;
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', cardId);
            if (e.currentTarget) {
                e.currentTarget.classList.add('opacity-40', 'scale-95');
            }
        }
        function handleDragOver(e) {
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
        }
        function handleDrop(e, targetCardId) {
            e.preventDefault();
            if (!draggedCardId || draggedCardId === targetCardId) return;
            const mode = document.getElementById('home-game-mode').value;
            const humanPlayer = (mode === 'bot') ? (players.find(p => !p.isBot) || players[0]) : players[activePlayerIndex];
            if (humanPlayer && humanPlayer.hand) {
                const fromIdx = humanPlayer.hand.findIndex(c => c.id === draggedCardId);
                const toIdx = humanPlayer.hand.findIndex(c => c.id === targetCardId);
                if (fromIdx !== -1 && toIdx !== -1) {
                    const [movedCard] = humanPlayer.hand.splice(fromIdx, 1);
                    humanPlayer.hand.splice(toIdx, 0, movedCard);
                    updateUI();
                }
            }
            draggedCardId = null;
        }
        function handleDragEnd(e) {
            if (e.currentTarget) {
                e.currentTarget.classList.remove('opacity-40', 'scale-95');
            }
            draggedCardId = null;
        }
        function handleTouchStart(e, cardId) {
            touchDraggedCardId = cardId;
        }
        function handleTouchMove(e) {
            if (!touchDraggedCardId) return;
            const touch = e.touches[0];
            const targetEl = document.elementFromPoint(touch.clientX, touch.clientY);
            const cardContainer = targetEl ? targetEl.closest('.card-container') : null;
            document.querySelectorAll('#player-hand .card-container').forEach(c => c.classList.remove('ring-2', 'ring-yellow-400'));
            if (cardContainer && cardContainer.dataset.cardId && cardContainer.dataset.cardId !== touchDraggedCardId) {
                cardContainer.classList.add('ring-2', 'ring-yellow-400');
            }
        }
        function handleTouchEnd(e) {
            document.querySelectorAll('#player-hand .card-container').forEach(c => c.classList.remove('ring-2', 'ring-yellow-400'));
            if (!touchDraggedCardId) return;
            const touch = e.changedTouches[0];
            const targetEl = document.elementFromPoint(touch.clientX, touch.clientY);
            const cardContainer = targetEl ? targetEl.closest('.card-container') : null;
            if (cardContainer && cardContainer.dataset.cardId && cardContainer.dataset.cardId !== touchDraggedCardId) {
                const targetCardId = cardContainer.dataset.cardId;
                const mode = document.getElementById('home-game-mode').value;
                const humanPlayer = (mode === 'bot') ? (players.find(p => !p.isBot) || players[0]) : players[activePlayerIndex];
                if (humanPlayer && humanPlayer.hand) {
                    const fromIdx = humanPlayer.hand.findIndex(c => c.id === touchDraggedCardId);
                    const toIdx = humanPlayer.hand.findIndex(c => c.id === targetCardId);
                    if (fromIdx !== -1 && toIdx !== -1) {
                        const [movedCard] = humanPlayer.hand.splice(fromIdx, 1);
                        humanPlayer.hand.splice(toIdx, 0, movedCard);
                        updateUI();
                    }
                }
            }
            touchDraggedCardId = null;
        }
        function createCardDOM(card, isInteractive = false, isDraggable = false) {
            const container = document.createElement('div');
            container.className = "card-container relative flex-shrink-0 transition-transform";
            if (isDraggable) {
                container.setAttribute('draggable', 'true');
                container.setAttribute('data-card-id', card.id);
                container.addEventListener('dragstart', (e) => handleDragStart(e, card.id));
                container.addEventListener('dragover', (e) => handleDragOver(e));
                container.addEventListener('drop', (e) => handleDrop(e, card.id));
                container.addEventListener('dragend', (e) => handleDragEnd(e));
                container.addEventListener('touchstart', (e) => handleTouchStart(e, card.id), { passive: true });
                container.addEventListener('touchmove', (e) => handleTouchMove(e), { passive: true });
                container.addEventListener('touchend', (e) => handleTouchEnd(e));
            }
            const isPlayable = isInteractive && checkCardPlayable(card);
            const isWild = card.type === CARD_TYPES.WILD;
            const cObj = COLORS[card.color];
            let elementBg = isWild ? 'bg-gradient-to-br from-purple-600 via-indigo-600 to-slate-900' : (cObj ? cObj.bg : 'bg-slate-800');
            let borderCls = isPlayable ? 'border-yellow-400 scale-105' : 'border-slate-800 hover:border-slate-700';
            let subIcon = isWild ? 'fa-wand-magic-sparkles' : (cObj ? cObj.icon : 'fa-circle');
            let nameDisplay = isWild ? card.value : `${card.color} (${cObj ? cObj.name : ''})`;
            container.innerHTML = `
                <div onclick="${isInteractive ? `playerPlayCard('${card.id}')` : ''}" class="poke-card-inner transition w-20 h-28 sm:w-28 sm:h-40 ${elementBg} rounded-lg sm:rounded-xl border-2 sm:border-4 ${borderCls} relative overflow-hidden flex flex-col justify-between p-1 sm:p-2 select-none ${isDraggable ? 'cursor-grab active:cursor-grabbing' : 'cursor-pointer'}">
                    <div class="absolute top-0.5 left-0.5 sm:top-1 sm:left-1 w-3.5 h-3.5 sm:w-5 sm:h-5 rounded-full bg-black/40 flex items-center justify-center text-[8px] font-black text-white">
                        <i class="fa-solid ${subIcon} text-[6px] sm:text-[8px]"></i>
                    </div>
                    <div class="w-full h-11 sm:h-20 rounded-md sm:rounded-lg flex flex-col items-center justify-center mt-1 sm:mt-3 text-center p-0.5 sm:p-1 relative z-10" style="background: radial-gradient(circle, rgba(255,255,255,0.15) 20%, transparent 80%)">
                        <i class="fa-solid ${subIcon} text-sm sm:text-3xl text-white drop-shadow"></i>
                        <span class="text-[6px] sm:text-[8px] font-mono tracking-wider font-bold mt-0.5 sm:mt-1 text-white uppercase drop-shadow truncate max-w-full">${nameDisplay}</span>
                    </div>
                    <div class="absolute inset-0 flex items-center justify-center z-0 opacity-40">
                        <span class="text-2xl sm:text-6xl font-black font-mono select-none text-slate-100">${card.value}</span>
                    </div>
                    <div class="text-right z-10">
                        <span class="text-[9px] sm:text-xs font-mono font-black text-white drop-shadow">${card.value}</span>
                    </div>
                    ${isInteractive && !isPlayable ? '<div class="absolute inset-0 bg-slate-950/70 z-20 rounded-md sm:rounded-lg pointer-events-none"></div>' : ''}
                </div>
            `;
            return container;
        }
        function connectHomeOnlineRoom() {
            const server = document.getElementById('home-php-server-url').value;
            const code = document.getElementById('home-online-room-code').value;
            if (!server || !code) {
                showToast("Please input both the Server URL and Room Code!");
                return;
            }
            customServerUrl = server;
            roomCode = code;
            logBattle(`Connecting to server: ${server} [${code}]...`, "text-yellow-400");
            fetch(server, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'sync', room_code: code })
            })
            .then(res => res.json())
            .then(data => {
                logBattle(`Connected! Joined room channel [${code}]. Ready.`, "text-green-400");
                transitionToArena();
            })
            .catch(err => {
                logBattle(`Request failed. Defaulting to Simulated Online Mode.`, "text-red-400");
                transitionToArena();
            });
        }
        function openPHPExporter() {
            document.getElementById('php-modal').classList.remove('hidden');
        }
        function closePHPExporter() {
            document.getElementById('php-modal').classList.add('hidden');
        }
        function copyPHPScript() {
            const copyText = document.getElementById("php-code");
            copyText.select();
            copyText.setSelectionRange(0, 99999);
            document.execCommand("copy");
            showToast("Copied script code to clipboard successfully!");
        }
        function openRulebook() {
            document.getElementById('rulebook-modal').classList.remove('hidden');
        }
        function closeRulebook() {
            document.getElementById('rulebook-modal').classList.add('hidden');
        }
        let onlinePollTimer = null;
        let onlineRoomCode = null;
        let onlinePlayerId = null;
        let isOnlineActive = false;
        function switchOnlineTab(tab) {
            const createBtn = document.getElementById('tab-btn-create');
            const joinBtn = document.getElementById('tab-btn-join');
            const createPanel = document.getElementById('online-create-panel');
            const joinPanel = document.getElementById('online-join-panel');
            if (tab === 'create') {
                createBtn.className = "flex-1 py-1 rounded-lg text-[9px] font-bold font-mono bg-blue-600 text-white";
                joinBtn.className = "flex-1 py-1 rounded-lg text-[9px] font-bold font-mono text-slate-400 hover:text-slate-200";
                createPanel.classList.remove('hidden');
                joinPanel.classList.add('hidden');
            } else {
                joinBtn.className = "flex-1 py-1 rounded-lg text-[9px] font-bold font-mono bg-blue-600 text-white";
                createBtn.className = "flex-1 py-1 rounded-lg text-[9px] font-bold font-mono text-slate-400 hover:text-slate-200";
                joinPanel.classList.remove('hidden');
                createPanel.classList.add('hidden');
                refreshPublicRoomsPHP();
            }
        }
        function executeCreateRoomPHP() {
            const hostName = document.getElementById('create-host-name').value || 'Trainer 1';
            const maxPlayers = parseInt(document.getElementById('create-max-players').value);
            const botCount = parseInt(document.getElementById('create-bot-count').value);
            const isPublic = document.getElementById('create-room-visibility').value === 'true';
            fetch('index.php?api=create_room', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    host_name: hostName,
                    partner: selectedStarter,
                    max_players: maxPlayers,
                    bot_count: botCount,
                    is_public: isPublic
                })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    onlineRoomCode = data.room_code;
                    onlinePlayerId = data.player_id;
                    isOnlineActive = true;
                    const visLabel = isPublic ? "Public" : "Private";
                    showToast(`Room ${data.room_code} (${visLabel}) Created! Share code with friends.`);
                    transitionToArena();
                    startOnlinePolling();
                } else {
                    showToast(data.message || "Failed to create room!");
                }
            })
            .catch(err => {
                showToast("Error connecting to server!");
            });
        }
        function executeJoinRoomPHP(code = null) {
            const roomCode = code || document.getElementById('join-room-code-input').value.toUpperCase();
            const playerName = document.getElementById('join-player-name-input').value || 'Challenger';
            if (!roomCode) {
                showToast("Please enter a Room Code!");
                return;
            }
            fetch('index.php?api=join_room', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    room_code: roomCode,
                    player_name: playerName,
                    partner: selectedStarter
                })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    onlineRoomCode = data.room_code;
                    onlinePlayerId = data.player_id;
                    isOnlineActive = true;
                    showToast(`Joined Room ${data.room_code}!`);
                    transitionToArena();
                    startOnlinePolling();
                } else {
                    showToast(data.message || "Could not join room!");
                }
            })
            .catch(err => {
                showToast("Error joining room!");
            });
        }
        function refreshPublicRoomsPHP() {
            fetch('index.php?api=list_rooms')
            .then(res => res.json())
            .then(data => {
                const listEl = document.getElementById('public-rooms-list');
                listEl.innerHTML = '';
                if (data.success && data.rooms && data.rooms.length > 0) {
                    data.rooms.forEach(r => {
                        const item = document.createElement('div');
                        item.className = "flex justify-between items-center bg-slate-900 p-1.5 rounded text-[8px] font-mono border border-slate-800 hover:border-yellow-400 cursor-pointer";
                        item.onclick = () => executeJoinRoomPHP(r.room_code);
                        item.innerHTML = `
                            <div>
                                <span class="text-yellow-400 font-bold">${r.room_code}</span>
                                <span class="text-slate-300 ml-1">by ${r.host_name}</span>
                            </div>
                            <div class="flex items-center gap-1">
                                <span class="text-slate-400">${r.player_count}/${r.max_players} Players</span>
                                <span class="bg-blue-600 text-white px-1 py-0.5 rounded font-bold">JOIN</span>
                            </div>
                        `;
                        listEl.appendChild(item);
                    });
                } else {
                    listEl.innerHTML = '<span class="text-[8px] text-slate-500 italic block text-center py-1">No open public rooms found. Create one!</span>';
                }
            })
            .catch(err => {});
        }
        function startOnlinePolling() {
            if (onlinePollTimer) clearInterval(onlinePollTimer);
            pollOnlineState();
            onlinePollTimer = setInterval(pollOnlineState, 1500);
        }
        function pollOnlineState() {
            if (!isOnlineActive || !onlineRoomCode) return;
            fetch('index.php?api=get_state', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    room_code: onlineRoomCode,
                    player_id: onlinePlayerId
                })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    syncStateToUI(data);
                }
            })
            .catch(err => {});
        }
        function syncStateToUI(data) {
            activePlayerIndex = data.active_player_index;
            direction = data.direction;
            pendingDraw = data.pending_draw;
            activeWildType = data.active_wild_type;
            matchActive = data.match_active;
            deck = Array(data.deck_count).fill({});
            discardPile = [data.top_card];
            players = data.players.map(p => ({
                id: p.id,
                name: p.name,
                isBot: p.is_bot,
                hand: p.hand,
                gotchaDeclared: p.gotcha_declared
            }));
            if (data.rankings && Array.isArray(data.rankings)) {
                matchRankings = data.rankings;
            }
            if (data.logs && data.logs.length > 0) {
                const battleBox = document.getElementById('battle-logs');
                battleBox.innerHTML = '';
                data.logs.forEach(log => {
                    const item = document.createElement('div');
                    item.className = 'text-slate-300';
                    item.innerHTML = `&gt; ${log}`;
                    battleBox.appendChild(item);
                });
                battleBox.scrollTop = battleBox.scrollHeight;
            }
            if (!matchActive && (data.winner || (data.rankings && data.rankings.length > 0))) {
                if (onlinePollTimer) {
                    clearInterval(onlinePollTimer);
                    onlinePollTimer = null;
                }
                showToast(`🎮 MATCH COMPLETED! ${data.winner || 'Game'} won!`);
                checkGameOver();
            }
            updateUI();
        }
        function playerPlayCardOnline(cardId, wildColor = null) {
            fetch('index.php?api=play_card', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    room_code: onlineRoomCode,
                    player_id: onlinePlayerId,
                    card_id: cardId,
                    wild_color: wildColor
                })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    pollOnlineState();
                } else {
                    showToast(data.message || "Cannot play card!");
                }
            });
        }
        function playerDrawCardOnline() {
            fetch('index.php?api=draw_card', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    room_code: onlineRoomCode,
                    player_id: onlinePlayerId
                })
            })
            .then(res => res.json())
            .then(data => {
                if (data.success) {
                    pollOnlineState();
                } else {
                    showToast(data.message || "Cannot draw card!");
                }
            });
        }
window.onload = function() {
        }
    </script>
</body>
</html>
