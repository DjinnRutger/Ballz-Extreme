import express from 'express';
import fs from 'fs';
import path from 'path';
import helmet from 'helmet';

const app = express();
const PORT = process.env.PORT || 3000;
const __dirname = path.resolve();
const DATA_FILE = path.join(__dirname, 'stats.json');

app.use(helmet());
app.use(express.json());
app.use(express.static(__dirname));

function loadStats() {
  try {
    const raw = fs.readFileSync(DATA_FILE, 'utf-8');
    return JSON.parse(raw);
  } catch (e) {
    return { totalGames: 0, highScore: 0, highScoreAt: null };
  }
}

function saveStats(stats) {
  fs.writeFileSync(DATA_FILE, JSON.stringify(stats, null, 2));
}

app.get('/api/stats', (req, res) => {
  res.json(loadStats());
});

app.post('/api/game-complete', (req, res) => {
  const { score } = req.body || {};
  if (typeof score !== 'number' || score < 0 || score > 100000) {
    return res.status(400).json({ error: 'Invalid score' });
  }
  const stats = loadStats();
  stats.totalGames += 1;
  if (score > stats.highScore) {
    stats.highScore = score;
    stats.highScoreAt = new Date().toISOString();
  }
  saveStats(stats);
  res.json(stats);
});

app.listen(PORT, () => {
  console.log(`Stats server running on port ${PORT}`);
});
