import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { after, afterEach, before, test } from 'node:test';
import express from 'express';
import { Server } from 'socket.io';
import { io as connectSocket } from 'socket.io-client';
import pool from '../src/config/db.js';
import { startRealtime } from '../src/realtime/io.js';
import edgeRoutes from '../src/routes/edge.js';

// Tokens look like "{user id}|x". This fake keeps the tests away from any real database.
const ROLES = { 1: 'patient', 2: 'responder', 3: 'logistics', 4: 'admin', 5: 'doh_officer' };
pool.query = async (sql, params = []) =>
  sql.includes('personal_access_tokens')
    ? { rows: ROLES[params[0]] ? [{ tokenable_id: params[0] }] : [] }
    : { rows: [{ id: params[0], role: ROLES[params[0]], name: 'Test' }] };

let server;
let io;
let base;
let sockets = [];

before(async () => {
  process.env.EDGE_DEVICE_API_KEY = 'test-edge-key';
  const app = express();
  app.use(express.json());
  app.use('/api/edge', edgeRoutes);
  server = createServer(app);
  io = new Server(server);
  startRealtime(io);
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve));
  base = `http://127.0.0.1:${server.address().port}`;
});
afterEach(() => {
  sockets.forEach((socket) => socket.disconnect());
  sockets = [];
});
after(() => io.close());

const connect = (userId) => {
  const socket = connectSocket(base, {
    transports: ['websocket'],
    reconnection: false,
    forceNew: true,
    auth: userId ? { token: `${userId}|x` } : undefined,
  });
  sockets.push(socket);
  return new Promise((resolve, reject) => {
    socket.once('connect', () => resolve(socket));
    socket.once('connect_error', reject);
  });
};

/** Opens a report as a responder and collects the readings it receives. */
const openReport = async (subscription) => {
  const socket = await connect(2);
  const readings = [];
  socket.on('pcr:edge-vitals', (payload) => readings.push(payload.reading.pulse));
  socket.emit('pcr:subscribe', subscription);
  return readings;
};

const settle = () => new Promise((resolve) => setTimeout(resolve, 100));

const sendReading = async (target) => {
  await settle();
  const res = await fetch(`${base}/api/edge/pcr-ingest`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', 'X-Edge-Key': 'test-edge-key' },
    body: JSON.stringify({ ...target, reading: { heart_rate: 88 } }),
  });
  await settle();
  return res.status;
};

test('only medical staff can connect to the feed', async () => {
  for (const userId of [null, 99, 1, 3]) await assert.rejects(connect(userId));
  for (const userId of [2, 4, 5]) await connect(userId);
});

test('a reading reaches its own report and no other', async () => {
  const own = await openReport({ caseNo: 'PCR-1' });
  const other = await openReport({ caseNo: 'PCR-2' });
  const blank = await openReport({});

  assert.equal(await sendReading({ case_no: 'PCR-1' }), 202);

  assert.deepEqual(own, [88]);
  assert.deepEqual(other, []);
  assert.deepEqual(blank, []);
});

test('a report matching on both case and patient gets the reading once', async () => {
  const own = await openReport({ caseNo: 'PCR-1', patientUuid: 'patient-1' });

  await sendReading({ case_no: 'PCR-1', patient_uuid: 'patient-1' });

  assert.deepEqual(own, [88]);
});

test('case numbers match despite different spacing and capitals', async () => {
  const own = await openReport({ caseNo: ' pcr-1 ' });

  await sendReading({ case_no: 'PCR-1' });

  assert.deepEqual(own, [88]);
});

test('a reading that names no case or patient is refused', async () => {
  const report = await openReport({ caseNo: 'PCR-1' });

  assert.equal(await sendReading({}), 400);
  assert.equal(await sendReading({ case_no: '  ' }), 400);

  assert.deepEqual(report, []);
});
