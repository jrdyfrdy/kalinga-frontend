import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { after, before, beforeEach, test } from 'node:test';
import express from 'express';
import pool from '../src/config/db.js';
import routes from '../src/routes/index.js';

// Every query goes through this fake, so the tests never open a database connection.
const ROLES = { 1: 'patient', 2: 'responder', 3: 'logistics', 4: 'admin', 5: 'doh_officer' };
const SECRET = 'test-secret';
let privateQueries;

pool.query = async (sql, params = []) => {
  if (sql.includes('personal_access_tokens')) {
    const valid = params[1] === createHash('sha256').update(SECRET).digest('hex');
    return { rows: valid ? [{ tokenable_id: Number(params[0]) }] : [] };
  }
  if (/FROM users WHERE id/.test(sql)) {
    return { rows: [{ id: params[0], role: ROLES[params[0]], name: 'Test' }] };
  }
  if (/(FROM|INTO|UPDATE) (incidents|patients|triage_cases|responders)/.test(sql)) privateQueries += 1;
  if (sql.includes('COUNT(*)')) return { rows: [{ count: '1' }] };
  return { rows: [{ id: 7, description: 'private details' }] };
};

let server;
let base;

before(async () => {
  const app = express();
  app.use(express.json());
  app.use('/api', routes);
  server = app.listen(0, '127.0.0.1');
  await new Promise((resolve) => server.once('listening', resolve));
  base = `http://127.0.0.1:${server.address().port}/api`;
});
after(() => server.close());
beforeEach(() => { privateQueries = 0; });

const call = (path, userId, method = 'GET', body = {}) =>
  fetch(base + path, {
    method,
    headers: {
      'Content-Type': 'application/json',
      ...(userId && { Authorization: `Bearer ${userId}|${SECRET}` }),
    },
    ...(method === 'PUT' && { body: JSON.stringify(body) }),
  });

const INCIDENT_ROUTES = [
  ['GET', '/incidents'],
  ['GET', '/incidents/7'],
  ['GET', '/dashboard/incidents/realtime'],
];
const RESPONDER_ROUTES = [
  ['GET', '/responders'],
  ['GET', '/responders/active'],
  ['GET', '/responders/7'],
];
const PATIENT_ROUTES = [
  ['GET', '/triage'],
  ['GET', '/triage/patients'],
  ['GET', '/hospitals/7/patients'],
];

const assertAccess = async ([method, path], { allowed, denied }) => {
  assert.equal((await call(path, null, method)).status, 401);
  for (const userId of denied) assert.equal((await call(path, userId, method)).status, 403);
  assert.equal(privateQueries, 0);

  for (const userId of allowed) assert.equal((await call(path, userId, method)).status, 200);
};

for (const route of [...INCIDENT_ROUTES, ...RESPONDER_ROUTES]) {
  test(`${route.join(' ')} is for staff only`, () =>
    assertAccess(route, { allowed: [2, 3, 4, 5], denied: [1] }));
}

for (const route of PATIENT_ROUTES) {
  test(`${route.join(' ')} is for medical staff only`, () =>
    assertAccess(route, { allowed: [2, 4, 5], denied: [1, 3] }));
}

test('incidents cannot be created, changed or deleted here, not even by an admin', async () => {
  for (const [method, path] of [['POST', '/incidents'], ['PUT', '/incidents/7'], ['DELETE', '/incidents/7']]) {
    assert.equal((await call(path, 4, method)).status, 404);
  }
  assert.equal(privateQueries, 0);
});

test('only an admin can edit a responder record', () =>
  assertAccess(['PUT', '/responders/7'], { allowed: [4, 5], denied: [1, 2, 3] }));

test('duty status is changed only by the responder or an admin', async () => {
  const setDuty = (userId, targetId) =>
    call(`/responders/${targetId}/status`, userId, 'PUT', { status: 'On Duty' });

  assert.equal((await setDuty(null, 2)).status, 401);
  assert.equal((await setDuty(1, 2)).status, 403);
  assert.equal((await setDuty(1, 1)).status, 403);
  assert.equal((await setDuty(3, 2)).status, 403);
  assert.equal((await setDuty(2, 6)).status, 403);
  assert.equal(privateQueries, 0);

  assert.equal((await setDuty(2, 2)).status, 200);
  assert.equal((await setDuty(4, 2)).status, 200);
});

test('counts without patient details stay public', async () => {
  for (const path of ['/triage/stats', '/triage/7', '/hospitals/patient-distribution']) {
    const res = await call(path);
    assert.equal(res.status, 200);
    assert.doesNotMatch(await res.text(), /private details/);
  }
});

test('search finds incidents and responders for staff only', async () => {
  for (const userId of [null, 1]) {
    const { data } = await (await call('/search?q=fire', userId)).json();
    assert.deepEqual(data.incidents, []);
    assert.deepEqual(data.responders, []);
    assert.equal(data.hospitals.length, 1);
  }
  assert.equal(privateQueries, 0);

  const { data } = await (await call('/search?q=fire', 2)).json();
  assert.equal(data.incidents.length, 1);
  assert.equal(data.responders.length, 1);
});
