// Stands in for the automation project in development: verifies a signed event the way the contract
// asks, remembers what it accepted and lets the tests ask for it. Node standard library only.
//
//   POST   /hook      an event: 202 accepted, 200 when its id was seen before
//   GET    /received  the last accepted events, and the requests failed on purpose
//   DELETE /received  forget all of them
//   POST   /mode      {"fail": N, "match": "text"}: answer 500 to the next N events (with `match`,
//                     only to those whose body holds that text), so that retries can be tried. Each
//                     `match` has its own count, so tests that run at once leave each other alone
//   GET    /healthz
import { createHmac, timingSafeEqual } from 'node:crypto';
import { createServer } from 'node:http';

const secret = process.env.FIXWELL_WEBHOOK_SECRET ?? '';
if (secret.trim() === '') {
  console.error('mock-receiver: FIXWELL_WEBHOOK_SECRET is empty');
  process.exit(1);
}

const PORT = 8080;
const MAX_BYTES = 16 * 1024;
const TOLERANCE_SECONDS = 300;
const KEPT = 50;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const KEPT_HEADERS = [
  'content-type',
  'user-agent',
  'x-fixwell-event',
  'x-fixwell-delivery',
  'x-fixwell-timestamp',
  'x-fixwell-signature',
];

let events = [];
let refused = [];
// Events still to be failed, by the text their body must hold ('' is any).
const failures = new Map();
const seen = new Set();

// The bytes of the request body, or null when there are more than `MAX_BYTES`.
async function read(request) {
  const chunks = [];
  let size = 0;
  for await (const chunk of request) {
    size += chunk.length;
    if (size <= MAX_BYTES) chunks.push(chunk);
  }
  return size > MAX_BYTES ? null : Buffer.concat(chunks);
}

function signed(headers, body) {
  const timestamp = headers['x-fixwell-timestamp'] ?? '';
  if (
    !/^application\/json\b/.test(headers['content-type'] ?? '') ||
    headers['x-fixwell-event'] !== 'inquiry.created' ||
    !UUID.test(headers['x-fixwell-delivery'] ?? '') ||
    !/^\d{1,12}$/.test(timestamp) ||
    Math.abs(Date.now() / 1000 - Number(timestamp)) > TOLERANCE_SECONDS
  ) {
    return false;
  }
  const digest = createHmac('sha256', secret).update(`${timestamp}.`).update(body).digest('hex');
  const expected = Buffer.from(`sha256=${digest}`);
  const given = Buffer.from(headers['x-fixwell-signature'] ?? '');
  return given.length === expected.length && timingSafeEqual(given, expected);
}

function hook(request, body) {
  if (body === null) return [413, { error: 'too large' }];
  if (!signed(request.headers, body)) return [401, { error: 'not signed correctly' }];

  let event;
  try {
    event = JSON.parse(body.toString('utf8'));
  } catch {
    event = null;
  }
  if (typeof event?.id !== 'string' || !UUID.test(event.id)) return [400, { error: 'not an event' }];

  const headers = Object.fromEntries(
    KEPT_HEADERS.map((name) => [name, request.headers[name] ?? null]),
  );
  const match = [...failures.keys()].find((text) => failures.get(text) > 0 && body.includes(text));
  if (match !== undefined) {
    failures.set(match, failures.get(match) - 1);
    refused = [...refused, { headers, event }].slice(-KEPT);
    return [500, { error: 'failing on purpose' }];
  }
  if (seen.has(event.id)) return [200, { duplicate: true }];

  seen.add(event.id);
  events = [...events, { headers, event }].slice(-KEPT);
  return [202, { accepted: true }];
}

function mode(body) {
  let wanted;
  try {
    wanted = JSON.parse(body?.toString('utf8') ?? '');
  } catch {
    wanted = null;
  }
  const { fail, match = '' } = wanted ?? {};
  if (!Number.isInteger(fail) || fail < 0 || fail > 100 || typeof match !== 'string') {
    return [400, { error: 'expected {"fail": N}' }];
  }
  failures.set(match, fail);
  return [200, { fail }];
}

async function answer(request) {
  const route = `${request.method} ${request.url}`;
  switch (route) {
    case 'POST /hook':
      return hook(request, await read(request));
    case 'POST /mode':
      return mode(await read(request));
    case 'GET /received':
      return [200, { events, refused }];
    case 'DELETE /received':
      events = [];
      refused = [];
      seen.clear();
      failures.clear();
      return [200, { events, refused }];
    case 'GET /healthz':
      return [200, { ok: true }];
    default:
      return [404, { error: 'not found' }];
  }
}

const server = createServer(async (request, response) => {
  let status = 500;
  let reply = { error: 'failed' };
  try {
    [status, reply] = await answer(request);
  } catch (error) {
    console.error(`mock-receiver: ${error.message}`);
  }
  response.writeHead(status, { 'content-type': 'application/json' });
  response.end(JSON.stringify(reply));
  // The health check would drown the log. Bodies are never logged.
  if (request.url !== '/healthz') console.log(`${request.method} ${request.url} ${status}`);
});

server.listen(PORT, () => console.log(`mock-receiver: listening on ${PORT}`));
process.on('SIGTERM', () => process.exit(0));
