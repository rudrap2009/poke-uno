<?php
if (file_exists(__DIR__ . '/log.php')) require_once __DIR__ . '/log.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Poké-UNO v1 (Barebones)</title>
    <style>
        body { font-family: monospace; background: #121212; color: #fff; text-align: center; padding: 20px; }
        .card { display: inline-block; padding: 15px 20px; margin: 5px; border-radius: 8px; font-weight: bold; cursor: pointer; border: 2px solid #fff; }
        .Fire { background: #e53e3e; } .Water { background: #3182ce; } .Grass { background: #38a169; } .Lightning { background: #d69e2e; }
        .btn { padding: 10px 20px; font-size: 16px; margin: 10px; cursor: pointer; background: #ee1515; color: white; border: none; border-radius: 5px; }
        #log { max-height: 120px; overflow-y: auto; background: #222; padding: 10px; margin-top: 15px; text-align: left; }
    </style>
</head>
<body>
    <h1>Poké-UNO - Version 1 (Minimal)</h1>
    <p>Nav: <a href="index_v1.php" style="color:#f6e05e">v1 (120 lines)</a> | <a href="index_v2.php" style="color:#aaa">v2</a> | <a href="index_v3.php" style="color:#aaa">v3</a> | <a href="index_v4.php" style="color:#aaa">v4</a></p>
    
    <div>
        <h3>Top Discard: <span id="top-card" class="card">---</span></h3>
        <p>Turn: <strong id="current-turn">Player</strong></p>
    </div>

    <div>
        <h3>Opponent Hand (<span id="bot-count">7</span> cards)</h3>
        <div id="bot-hand"></div>
    </div>

    <div style="margin: 20px 0;">
        <button class="btn" onclick="drawCard()">Draw Card</button>
        <button class="btn" style="background:#555" onclick="resetGame()">New Game</button>
    </div>

    <div>
        <h3>Your Hand</h3>
        <div id="player-hand"></div>
    </div>

    <div id="log"></div>

    <script>
        const colors = ['Fire', 'Water', 'Grass', 'Lightning'];
        let deck = [], playerHand = [], botHand = [], topCard = null, turn = 'player', gameOver = false;

        function createDeck() {
            deck = [];
            colors.forEach(c => {
                for (let i = 1; i <= 9; i++) deck.push({ color: c, value: i, id: c + '_' + i });
            });
            deck.sort(() => Math.random() - 0.5);
        }

        function log(msg) {
            const el = document.getElementById('log');
            el.innerHTML = `> ${msg}<br>` + el.innerHTML;
        }

        function initGame() {
            createDeck();
            playerHand = deck.splice(0, 7);
            botHand = deck.splice(0, 7);
            topCard = deck.pop();
            turn = 'player';
            gameOver = false;
            log("New game started! Match color or number.");
            render();
        }

        function render() {
            document.getElementById('top-card').className = 'card ' + topCard.color;
            document.getElementById('top-card').textContent = `${topCard.color} ${topCard.value}`;
            document.getElementById('current-turn').textContent = turn.toUpperCase();
            document.getElementById('bot-count').textContent = botHand.length;

            const pHand = document.getElementById('player-hand');
            pHand.innerHTML = '';
            playerHand.forEach((card, idx) => {
                const btn = document.createElement('div');
                btn.className = `card ${card.color}`;
                btn.textContent = `${card.color} ${card.value}`;
                btn.onclick = () => playCard(idx);
                pHand.appendChild(btn);
            });
        }

        function canPlay(card) {
            return card.color === topCard.color || card.value === topCard.value;
        }

        function playCard(idx) {
            if (turn !== 'player' || gameOver) return;
            const card = playerHand[idx];
            if (!canPlay(card)) { log(`Cannot play ${card.color} ${card.value}!`); return; }
            playerHand.splice(idx, 1);
            topCard = card;
            log(`Player played ${card.color} ${card.value}`);
            if (playerHand.length === 0) { log("🎉 YOU WIN!"); gameOver = true; render(); return; }
            turn = 'bot';
            render();
            setTimeout(botTurn, 1000);
        }

        function drawCard() {
            if (turn !== 'player' || gameOver) return;
            if (deck.length === 0) createDeck();
            const drawn = deck.pop();
            playerHand.push(drawn);
            log(`Player drew ${drawn.color} ${drawn.value}`);
            turn = 'bot';
            render();
            setTimeout(botTurn, 1000);
        }

        function botTurn() {
            if (gameOver) return;
            const playableIdx = botHand.findIndex(canPlay);
            if (playableIdx !== -1) {
                const card = botHand.splice(playableIdx, 1)[0];
                topCard = card;
                log(`Bot played ${card.color} ${card.value}`);
                if (botHand.length === 0) { log("🤖 BOT WINS!"); gameOver = true; render(); return; }
            } else {
                if (deck.length === 0) createDeck();
                const drawn = deck.pop();
                botHand.push(drawn);
                log(`Bot drew a card.`);
            }
            turn = 'player';
            render();
        }

        function resetGame() { initGame(); }
        initGame();
    </script>
</body>
</html>
