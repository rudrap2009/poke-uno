# Poké-UNO

A Pokémon-themed UNO card game built with PHP and vanilla JavaScript. Play against AI bots in local matches or connect with other players in online room.


## How to Play

### Local Mode
1. Select **LOCAL VS BOTS**
2. Choose number of opponents (1-3)
3. Click **LAUNCH BATTLE**
4. Play cards matching the top discard card color or value
5. Click the **DRAW** pile if you have no valid moves
6. Wild cards let you choose the active color
7. First player to clear all cards wins!

### Online Mode
1. Select **ONLINE ROOMS**
2. Enter your trainer name
3. Click **CREATE ONLINE ROOM** to host or **Refresh** to join existing rooms
4. Share your room code with friends
5. Game starts when max players join

## Game Rules

- **Match & Play**: Play a card matching the top card's color or number value
- **Draw Penalty**: +2 and Wild +4 cards stack penalties on the next player
- **Skip**: Skip the next player's turn
- **Reverse**: Change turn direction (acts as skip in 2-player games)
- **Wild**: Play any time; choose the active color
- **Draw**: If you can't play, draw cards (one at a time in local, or penalties in multiplayer)
- **Win Condition**: First player to empty their hand wins!

## Demo

👉 [**Click here to open PokeUno**](https://poke-uno.freedev.app)

## Screenshots

<img width="800" height="363" alt="image" src="https://github.com/user-attachments/assets/d4726cfa-aa7c-489a-a020-20b760f3b7bd" />


## Installation

1. Clone or download the repository
2. Place `index.php` on a PHP-enabled web server
3. Ensure the server has write permissions for the `/rooms` directory
4. Open `index.php` in your browser

## API Endpoints

- `GET index.php?api=list_rooms` - List all public waiting rooms
- `POST index.php?api=create_room` - Create a new room
- `GET index.php?api=get_room&code=XXXXX` - Fetch room data

## File Structure

```
poke-uno/
├── index.php
├── rooms/   (auto-created)
```

Enjoy your Pokémon card battles! 🎴⚡
</
