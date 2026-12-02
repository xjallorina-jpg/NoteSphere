const fs = require('fs');
const path = require('path');
const mysql = require('mysql2/promise');
const express = require('express');
const webpush = require('web-push');
const cors = require('cors');

const app = express();
app.use(cors());
app.use(express.json());

// On Vercel the VAPID keys come from environment variables (the deployment
// filesystem is read-only). Locally we keep the generated keys in vapid.json.
const vapidFile = path.join(__dirname, 'vapid.json');

function readJson(file, fallback) {
  try {
    return JSON.parse(fs.readFileSync(file, 'utf8'));
  } catch (_) {
    return fallback;
  }
}

let vapidKeys = {
  publicKey: process.env.VAPID_PUBLIC_KEY,
  privateKey: process.env.VAPID_PRIVATE_KEY,
};

if (!vapidKeys.publicKey || !vapidKeys.privateKey) {
  vapidKeys = readJson(vapidFile, null);
  if (!vapidKeys || !vapidKeys.publicKey || !vapidKeys.privateKey) {
    vapidKeys = webpush.generateVAPIDKeys();
    try {
      fs.writeFileSync(vapidFile, JSON.stringify(vapidKeys, null, 2));
    } catch (_) {
      // Read-only deployment: keys must be supplied via environment variables.
    }
  }
}

webpush.setVapidDetails(
  'mailto:admin@notesphere.local',
  vapidKeys.publicKey,
  vapidKeys.privateKey
);

// Subscriptions are stored in MySQL so they survive container restarts.
const pool = mysql.createPool({
  host: process.env.DB_HOST || 'localhost',
  port: Number(process.env.DB_PORT || 3306),
  user: process.env.DB_USER || process.env.DB_USERNAME || 'root',
  password: process.env.DB_PASS || process.env.DB_PASSWORD || '',
  database: process.env.DB_NAME || 'defaultdb',
  ssl:
    process.env.DB_SSL && process.env.DB_SSL !== '0'
      ? { rejectUnauthorized: false }
      : undefined,
  waitForConnections: true,
  connectionLimit: 2,
});

async function initDatabase() {
  await pool.execute(`
    CREATE TABLE IF NOT EXISTS push_subscriptions (
      endpoint VARCHAR(512) NOT NULL PRIMARY KEY,
      subscription_json LONGTEXT NOT NULL,
      user_id VARCHAR(128) NULL,
      created_at DATETIME NOT NULL,
      updated_at DATETIME NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
  `);
}

function toRecord(row) {
  const subscription = JSON.parse(row.subscription_json);
  return {
    ...subscription,
    user: row.user_id,
    createdAt: row.created_at,
    updatedAt: row.updated_at,
  };
}

async function loadSubscriptions() {
  const [rows] = await pool.execute('SELECT * FROM push_subscriptions');
  return rows.map(toRecord);
}

app.get('/', (_req, res) => {
  res.json({
    ok: true,
    service: 'NoteSphere push server',
    note: 'This is an internal service. Open the app at https://note-sphere-git-main-sharing2.vercel.app/',
  });
});

app.get('/health', (_req, res) => res.json({ ok: true }));

app.get('/vapid-public', (_req, res) => {
  res.json({ publicKey: vapidKeys.publicKey });
});

app.get('/status', async (_req, res) => {
  try {
    const subscriptions = await loadSubscriptions();
    res.json({ ok: true, subscriptions: subscriptions.length });
  } catch (error) {
    res.status(500).json({ ok: false, error: error.message });
  }
});

app.post('/subscribe', async (req, res) => {
  const subscription =
    req.body && req.body.subscription ? req.body.subscription : req.body;

  if (!subscription || !subscription.endpoint) {
    return res.status(400).json({ ok: false, error: 'Invalid subscription.' });
  }

  const user = req.body && req.body.user ? String(req.body.user) : null;
  const now = new Date().toISOString().slice(0, 19).replace('T', ' ');

  try {
    const [existing] = await pool.execute(
      'SELECT created_at FROM push_subscriptions WHERE endpoint = ?',
      [subscription.endpoint]
    );
    const createdAt = existing.length ? existing[0].created_at : now;

    await pool.execute(
      `INSERT INTO push_subscriptions
        (endpoint, subscription_json, user_id, created_at, updated_at)
       VALUES (?, ?, ?, ?, ?)
       ON DUPLICATE KEY UPDATE
        subscription_json = VALUES(subscription_json),
        user_id = VALUES(user_id),
        updated_at = VALUES(updated_at)`,
      [
        subscription.endpoint,
        JSON.stringify(subscription),
        user,
        createdAt,
        now,
      ]
    );

    const subscriptions = await loadSubscriptions();
    res.json({ ok: true, subscriptions: subscriptions.length });
  } catch (error) {
    res.status(500).json({ ok: false, error: error.message });
  }
});

app.post('/unsubscribe', async (req, res) => {
  const endpoint = req.body && req.body.endpoint ? req.body.endpoint : null;
  if (!endpoint) {
    return res
      .status(400)
      .json({ ok: false, error: 'Endpoint is required.' });
  }

  try {
    await pool.execute('DELETE FROM push_subscriptions WHERE endpoint = ?', [
      endpoint,
    ]);
    const subscriptions = await loadSubscriptions();
    res.json({ ok: true, subscriptions: subscriptions.length });
  } catch (error) {
    res.status(500).json({ ok: false, error: error.message });
  }
});

app.post('/notify', async (req, res) => {
  const body = req.body || {};
  const targetUserIds = Array.isArray(body.user_ids)
    ? body.user_ids.map(String)
    : null;
  const notificationPayload = { ...body };
  delete notificationPayload.user_ids;
  const payload = JSON.stringify(
    Object.keys(notificationPayload).length
      ? notificationPayload
      : { title: 'NoteSphere', body: 'New update' }
  );

  try {
    const subscriptions = await loadSubscriptions();
    const recipients = targetUserIds
      ? subscriptions.filter(
          (item) => item && targetUserIds.includes(String(item.user))
        )
      : subscriptions;

    const inactive = [];
    const results = await Promise.allSettled(
      recipients.map(async (subscription) => {
        try {
          await webpush.sendNotification(subscription, payload);
          return { ok: true };
        } catch (error) {
          if (error && (error.statusCode === 404 || error.statusCode === 410)) {
            inactive.push(subscription.endpoint);
          }
          throw error;
        }
      })
    );

    for (const endpoint of inactive) {
      await pool.execute('DELETE FROM push_subscriptions WHERE endpoint = ?', [
        endpoint,
      ]);
    }

    const sent = results.filter((result) => result.status === 'fulfilled').length;
    res.json({ ok: true, sent, total: recipients.length });
  } catch (error) {
    res.status(500).json({ ok: false, error: error.message });
  }
});

const port = Number(process.env.PORT || 4000);
initDatabase()
  .then(() => {
    app.listen(port, '0.0.0.0', () =>
      console.log(`Push server on ${port}`)
    );
  })
  .catch((error) => {
    console.error('Database initialization failed:', error.message);
    process.exit(1);
  });
