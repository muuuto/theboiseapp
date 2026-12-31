// Tests with a stand-in for Immich. Run them in this folder with:
//   docker run --rm -v "$PWD":/app -w /app node:24-alpine node --test
import assert from 'node:assert/strict';
import http from 'node:http';
import { after, before, beforeEach, test } from 'node:test';
import { createApp, createImmich, findAlbum, isShowable, pickPhotos, plainTitle } from './server.mjs';

const SECRET = 'a'.repeat(64);
const KEY = 'immich-key';
const uuid = (n) => `00000000-0000-4000-8000-${String(n).padStart(12, '0')}`;
const photo = (n, taken, more = {}) => ({
    id: uuid(n), type: 'IMAGE', visibility: 'timeline', isTrashed: false, originalFileName: `IMG_${n}.jpg`,
    localDateTime: taken, fileCreatedAt: taken, width: 4000, height: 3000, ...more,
});

let albums;
let assets;
let asked; // requests the stand-in received
let immichServer;
let app;
let base;
const listen = (server) => new Promise((resolve) => server.listen(0, '127.0.0.1', () => resolve(`http://127.0.0.1:${server.address().port}`)));

before(async () => {
    immichServer = http.createServer(async (req, res) => {
        let body = '';
        for await (const chunk of req) body += chunk;
        asked.push({ url: req.url, body: body ? JSON.parse(body) : null });
        const json = (status, data) => res.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(data));

        if (req.headers['x-api-key'] !== KEY) return json(401, { message: 'Invalid API key' });
        if (req.url.startsWith('/api/albums')) return json(200, albums);
        if (req.url === '/api/search/random') return json(200, assets);
        if (/^\/api\/assets\/[^/]+\/thumbnail/.test(req.url)) return res.writeHead(200, { 'Content-Type': 'image/jpeg', 'Content-Length': 4 }).end('jpeg');
        return json(404, { message: 'Not found' });
    });
    const url = await listen(immichServer);
    app = { url };
});

beforeEach(async () => {
    asked = [];
    albums = [{ id: uuid(900), albumName: 'Sicilia 2026', assetCount: 3, startDate: '2026-08-01T10:00:00.000Z', endDate: '2026-08-08T10:00:00.000Z' }];
    assets = [photo(1, '2026-08-01T10:00:00.000Z'), photo(2, '2026-08-02T10:00:00.000Z'), photo(3, '2026-08-03T10:00:00.000Z')];
    app.server?.close();
    app.server = createApp({ immich: createImmich({ url: app.url, key: KEY }), secret: SECRET });
    base = await listen(app.server);
});

after(() => {
    app.server.close();
    immichServer.close();
});

const ask = (body, secret = SECRET) => fetch(base + '/album', { method: 'POST', headers: { Authorization: `Bearer ${secret}` }, body: JSON.stringify(body) });

test('titles match despite capitals, quotes and spaces', () => {
    assert.equal(plainTitle("  L\u2019Aquila   e Dintorni "), plainTitle("l'aquila e dintorni"));
    assert.equal(plainTitle('Forli\u0300'), plainTitle('Forl\u00ec')); // the accent typed as a separate character
    assert.notEqual(plainTitle('Sicilia'), plainTitle('Sicilia 2026'));
});

test('albums with the same title are told apart by their dates, never guessed', () => {
    const list = [
        { id: 'a', albumName: 'Natale', startDate: '2024-12-24T10:00:00Z', endDate: '2024-12-26T10:00:00Z' },
        { id: 'b', albumName: 'Natale', startDate: '2025-12-24T10:00:00Z', endDate: '2025-12-26T10:00:00Z' },
    ];
    assert.equal(findAlbum(list, { title: 'natale', from: '2025-12-25', to: '2025-12-25' }).album.id, 'b');
    assert.equal(findAlbum(list, { title: 'natale', from: '2020-12-25', to: '2020-12-25' }).status, 'several_albums');
    assert.equal(findAlbum(list, { title: 'natale' }).status, 'several_albums');
    // A full and a reduced copy of the same trip: neither
    const copies = [...list, { ...list[1], id: 'c' }];
    assert.equal(findAlbum(copies, { title: 'natale', from: '2025-12-25', to: '2025-12-25' }).status, 'several_albums');
    assert.equal(findAlbum(list, { title: 'Pasqua' }).status, 'no_album');
    assert.equal(findAlbum(list, { title: '' }).status, 'no_album');
});

test('videos, screenshots, archived and deleted photos are left out', () => {
    const when = '2026-08-01T10:00:00Z';
    assert.ok(isShowable(photo(1, when)));
    assert.ok(!isShowable(photo(1, when, { type: 'VIDEO' })));
    assert.ok(!isShowable(photo(1, when, { originalFileName: 'Screenshot_20260801.png' })));
    assert.ok(!isShowable(photo(1, when, { visibility: 'archive' })));
    assert.ok(!isShowable(photo(1, when, { isTrashed: true })));
});

test('photos are spread over the days, in order, without bursts', () => {
    // 200 photos on the first day, a few on the others
    const many = Array.from({ length: 200 }, (_, n) => photo(n, new Date(Date.UTC(2026, 7, 1, 8, n * 2)).toISOString()));
    const few = [2, 3, 4].map((day) => photo(1000 + day, new Date(Date.UTC(2026, 7, day, 12)).toISOString()));
    for (let i = 0; i < 20; i++) {
        const picked = pickPhotos([...many, ...few], 12);
        assert.equal(picked.length, 12);
        assert.equal(new Set(picked.map((p) => p.id)).size, 12);
        for (const p of few) assert.ok(picked.includes(p));
        assert.deepEqual(picked, [...picked].sort((a, b) => a.localDateTime.localeCompare(b.localDateTime)));
    }

    // A burst of 10 and two other photos: only one of the burst, unless more are needed
    const burst = Array.from({ length: 10 }, (_, n) => photo(n, `2026-08-01T10:00:0${n}.000Z`));
    const others = [photo(50, '2026-08-01T12:00:00.000Z'), photo(51, '2026-08-01T15:00:00.000Z')];
    assert.equal(pickPhotos([...burst, ...others], 3).filter((p) => burst.includes(p)).length, 1);
    assert.equal(pickPhotos([...burst, ...others], 5).length, 5);
    assert.equal(pickPhotos(burst, 12).length, 10);
    assert.deepEqual(pickPhotos([], 12), []);
});

test('the website gets temporary links that open the photos', async () => {
    const response = await ask({ title: 'SICILIA 2026', from: '2026-08-01', to: '2026-08-08', count: 2 });
    assert.equal(response.status, 200);
    const { status, photos } = await response.json();
    assert.equal(status, 'ok');
    assert.equal(photos.length, 2);
    assert.deepEqual([photos[0].width, photos[0].height], [4000, 3000]);

    const search = asked.find((request) => request.url === '/api/search/random').body;
    assert.deepEqual(search.filter, { albumIds: { any: [uuid(900)] }, type: { eq: 'IMAGE' }, visibility: { eq: 'timeline' } });

    // With and without the public path in front: Tailscale removes it
    for (const prefix of ['', '/album-photos']) {
        const image = await fetch(base + prefix + photos[0].preview);
        assert.equal(image.status, 200);
        assert.equal(image.headers.get('content-type'), 'image/jpeg');
        assert.match(image.headers.get('cache-control'), /^private, max-age=\d+$/);
        assert.equal(await image.text(), 'jpeg');
    }
    assert.equal((await fetch(base + photos[0].thumbnail)).status, 200);
});

test('a link works only for its photo, its size and until it expires', async (t) => {
    const { photos } = await (await ask({ title: 'Sicilia 2026', count: 1 })).json();
    const [, , id, , expires, signature] = photos[0].preview.split('/');
    const other = id === uuid(1) ? uuid(2) : uuid(1);
    const status = async (path) => (await fetch(base + path)).status;

    assert.equal(await status(`/photo/${other}/preview/${expires}/${signature}`), 404);
    assert.equal(await status(`/photo/${id}/thumbnail/${expires}/${signature}`), 404);
    assert.equal(await status(`/photo/${id}/original/${expires}/${signature}`), 404);
    assert.equal(await status(`/photo/${id}/preview/${Number(expires) + 60}/${signature}`), 404);
    assert.equal(await status(`/photo/..%2f..%2falbums/preview/${expires}/${signature}`), 404);

    t.mock.timers.enable({ apis: ['Date'], now: Date.now() + 7 * 3600_000 });
    assert.equal(await status(photos[0].preview), 410);
});

test('without the secret nobody gets anything', async () => {
    assert.equal((await ask({ title: 'Sicilia 2026' }, 'wrong')).status, 401);
    assert.equal((await fetch(base + '/album', { method: 'POST', body: '{}' })).status, 401);
    assert.equal((await fetch(base + '/album')).status, 404);
    assert.equal((await fetch(base + '/api/albums')).status, 404);
    assert.equal((await fetch(base + '/')).status, 404);
    assert.equal(asked.length, 0);
    assert.equal((await fetch(base + '/health')).status, 200);
});

test('no match, no photos and bad requests', async () => {
    assert.deepEqual(await (await ask({ title: 'Mai esistito' })).json(), { status: 'no_album', photos: [] });
    assets = [photo(1, '2026-08-01T10:00:00.000Z', { type: 'VIDEO' })];
    assert.deepEqual(await (await ask({ title: 'Sicilia 2026' })).json(), { status: 'no_photos', photos: [] });
    assert.equal((await ask({ title: '' })).status, 422);
    assert.equal((await ask({ title: 5 })).status, 422);
    assert.equal((await ask('x'.repeat(20_000))).status, 422);
});

test('an Immich problem stays in the log, the website only hears it is unavailable', async (t) => {
    const logged = t.mock.method(console, 'error', () => {});
    const broken = createApp({ immich: createImmich({ url: app.url, key: 'old-key' }), secret: SECRET });
    const url = await listen(broken);
    const response = await fetch(url + '/album', { method: 'POST', headers: { Authorization: `Bearer ${SECRET}` }, body: JSON.stringify({ title: 'Sicilia 2026' }) });
    assert.equal(response.status, 502);
    assert.deepEqual(await response.json(), { error: 'Immich is not available' });
    assert.match(logged.mock.calls[0].arguments[1], /401.*Invalid API key/);
    broken.close();
});
