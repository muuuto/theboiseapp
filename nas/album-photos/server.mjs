// Album photos for theboise.it: a small program that runs on the NAS, between the website and Immich.
//
// The website asks "12 random photos of the album called X" (POST /album, with the shared secret).
// This program finds the album in Immich by its title, picks the photos and answers with temporary
// links (GET /photo/...), which the visitor's browser opens. The Immich key never leaves the NAS,
// nothing is written anywhere, and only the photos picked can be opened, until their link expires.
//
// No packages needed: only Node.js. Settings are in .env (see env.example), setup in README.md
import http from 'node:http';
import { createHash, createHmac, timingSafeEqual } from 'node:crypto';
import { pathToFileURL } from 'node:url';
import { Readable } from 'node:stream';
import { pipeline } from 'node:stream/promises';

const MAX_PHOTOS = 30;
const POOL = 250; // photos asked to Immich, to choose from
const LINK_SECONDS = 6 * 3600; // how long a photo link works
const ALBUMS_MS = 5 * 60_000; // the album list is asked again after 5 minutes...
const ALBUMS_RETRY_MS = 20_000; // ...or sooner when a title isn't found (an album just created)
const IMMICH_TIMEOUT_MS = 10_000;
const PREFIX = '/album-photos'; // the public path (Tailscale normally removes it before we see it)
const SIZES = ['preview', 'thumbnail']; // never the original file
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const SCREENSHOT = /screen[ _-]?shot|screen[ _-]?record|schermata/i;

// ---- Choosing the album and the photos ----

// Titles are compared ignoring capitals, accents typed differently, curly quotes and extra spaces
export function plainTitle(title) {
    return String(title ?? '')
        .normalize('NFKC')
        .replace(/[\u2018\u2019\u02bc`\u00b4]/g, "'")
        .replace(/[\u201c\u201d]/g, '"')
        .replace(/[\u2013\u2014]/g, '-')
        .replace(/\s+/g, ' ')
        .trim()
        .toLowerCase();
}

// The Immich album with this title. When several have it, the one with photos in the album's
// dates; if that doesn't settle it, none: better no photos than another album's
export function findAlbum(albums, { title, from, to }) {
    const wanted = plainTitle(title);
    const matches = wanted ? albums.filter((album) => plainTitle(album.albumName) === wanted) : [];
    if (matches.length <= 1) return { status: matches.length ? 'ok' : 'no_album', album: matches[0] };

    const day = 86_400_000;
    const start = Date.parse(from) - 2 * day;
    const end = Date.parse(to) + 3 * day;
    const inDates = matches.filter((album) => Date.parse(album.startDate) <= end && Date.parse(album.endDate) >= start);

    return inDates.length === 1 ? { status: 'ok', album: inDates[0] } : { status: 'several_albums' };
}

// Only normal photos: no videos, no screenshots, nothing archived, locked or in the trash
export function isShowable(asset) {
    return asset.type === 'IMAGE'
        && !asset.isTrashed
        && (asset.visibility ?? 'timeline') === 'timeline'
        && !SCREENSHOT.test(asset.originalFileName ?? '');
}

function shuffled(list) {
    const copy = [...list];
    for (let i = copy.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1));
        [copy[i], copy[j]] = [copy[j], copy[i]];
    }
    return copy;
}

// Random, but spread over the days of the trip: one photo from each day (days in random order), then
// a second one, and so on. Photos taken within a minute of one already picked (bursts, near
// duplicates) come only when there's nothing else. In the order they were taken
export function pickPhotos(assets, count) {
    const takenAt = (asset) => Date.parse(asset.localDateTime ?? asset.fileCreatedAt) || 0;
    const days = new Map();
    for (const asset of shuffled(assets)) {
        const day = String(asset.localDateTime ?? asset.fileCreatedAt ?? '').slice(0, 10);
        days.set(day, [...(days.get(day) ?? []), asset]);
    }

    const picked = [];
    const similar = [];
    const queues = shuffled([...days.values()]);
    while (picked.length < count && queues.some((queue) => queue.length)) {
        for (const queue of queues) {
            while (queue.length && picked.length < count) {
                const asset = queue.shift();
                if (picked.some((other) => Math.abs(takenAt(other) - takenAt(asset)) < 60_000)) {
                    similar.push(asset);
                    continue;
                }
                picked.push(asset);
                break;
            }
        }
    }

    return [...picked, ...similar.slice(0, count - picked.length)].sort((a, b) => takenAt(a) - takenAt(b));
}

// ---- Immich ----

class ImmichError extends Error {}

export function createImmich({ url, key }) {
    const base = url.replace(/\/+$/, '') + '/api';
    let albums = { at: 0, list: [] };

    async function call(path, options = {}) {
        let response;
        try {
            response = await fetch(base + path, {
                ...options,
                headers: { 'x-api-key': key, ...(options.body ? { 'Content-Type': 'application/json' } : {}) },
                signal: options.signal ?? AbortSignal.timeout(IMMICH_TIMEOUT_MS),
            });
        } catch (error) {
            throw new ImmichError(`Immich doesn't answer at ${url} (${error.cause?.code ?? error.name})`);
        }
        if (!response.ok) {
            const detail = await response.json().catch(() => null);
            throw new ImmichError(`Immich answered ${response.status} to ${path.split('?')[0]}: ${detail?.message ?? response.statusText}`);
        }
        return response;
    }

    async function listAlbums(maxAge = ALBUMS_MS) {
        if (Date.now() - albums.at > maxAge) {
            albums = { list: await (await call('/albums?isOwned=true')).json(), at: Date.now() };
        }
        return albums.list;
    }

    return {
        listAlbums,
        version: async () => (await call('/server/version')).json(),

        async album(wanted) {
            const found = findAlbum(await listAlbums(), wanted);
            return found.album ? found : findAlbum(await listAlbums(ALBUMS_RETRY_MS), wanted);
        },

        async randomPhotos(albumId, count) {
            const response = await call('/search/random', {
                method: 'POST',
                body: JSON.stringify({
                    filter: { albumIds: { any: [albumId] }, type: { eq: 'IMAGE' }, visibility: { eq: 'timeline' } },
                    size: POOL,
                }),
            });
            return pickPhotos((await response.json()).filter(isShowable), count);
        },

        image: (id, size, signal) => call(`/assets/${id}/thumbnail?size=${size}`, { signal }),
    };
}

// ---- The web server ----

const sha = (text) => createHash('sha256').update(String(text)).digest();
const same = (a, b) => timingSafeEqual(sha(a), sha(b));

export function createApp({ immich, secret }) {
    const sign = (id, size, expires) => createHmac('sha256', secret).update(`photo/${id}/${size}/${expires}`).digest('base64url');
    const link = (id, size, expires) => `/photo/${id}/${size}/${expires}/${sign(id, size, expires)}`;

    function json(res, status, body) {
        res.writeHead(status, { 'Content-Type': 'application/json', 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' });
        res.end(JSON.stringify(body));
    }

    async function readJson(req) {
        let text = '';
        for await (const chunk of req) {
            text += chunk;
            if (text.length > 10_000) return null;
        }
        try {
            return JSON.parse(text);
        } catch {
            return null;
        }
    }

    // The website asks for an album's photos
    async function album(req, res) {
        const token = /^Bearer (.+)$/.exec(req.headers.authorization ?? '')?.[1];
        if (!token || !same(token, secret)) return json(res, 401, { error: 'Wrong secret' });

        const wanted = await readJson(req);
        if (typeof wanted?.title !== 'string' || !wanted.title.trim()) return json(res, 422, { error: 'The title is missing' });
        const count = Math.min(MAX_PHOTOS, Math.max(1, Math.trunc(Number(wanted.count)) || 12));

        const { status, album: found } = await immich.album(wanted);
        if (!found) return json(res, 200, { status, photos: [] });

        const photos = await immich.randomPhotos(found.id, count);
        const expires = Math.floor(Date.now() / 1000) + LINK_SECONDS;

        return json(res, 200, {
            status: photos.length ? 'ok' : 'no_photos',
            photos: photos.map((photo) => ({
                preview: link(photo.id, 'preview', expires),
                thumbnail: link(photo.id, 'thumbnail', expires),
                width: photo.width ?? null,
                height: photo.height ?? null,
            })),
        });
    }

    // A visitor's browser opens a photo: the signature is the key, and it covers the expiry too
    async function photo(req, res, [id, size, expires, signature]) {
        const valid = UUID.test(id) && SIZES.includes(size) && /^\d{1,12}$/.test(expires) && same(signature, sign(id, size, expires));
        if (!valid) return json(res, 404, { error: 'Not found' });
        const left = Number(expires) - Math.floor(Date.now() / 1000);
        if (left <= 0) return json(res, 410, { error: 'This link has expired' });

        // The visitor closes the page: stop reading from Immich too
        const gone = new AbortController();
        res.on('close', () => gone.abort());
        const image = await immich.image(id, size, AbortSignal.any([gone.signal, AbortSignal.timeout(60_000)]));
        const type = image.headers.get('content-type') ?? '';
        if (!/^image\/(jpeg|webp|png|avif)$/.test(type)) {
            await image.body?.cancel();
            return json(res, 404, { error: 'Not found' });
        }

        const length = image.headers.get('content-length');
        res.writeHead(200, {
            'Content-Type': type,
            ...(length ? { 'Content-Length': length } : {}),
            'Cache-Control': `private, max-age=${left}`,
            'Cross-Origin-Resource-Policy': 'cross-origin',
            'X-Content-Type-Options': 'nosniff',
            'X-Robots-Tag': 'noindex',
        });
        if (req.method === 'HEAD') {
            await image.body?.cancel();
            return res.end();
        }
        await pipeline(Readable.fromWeb(image.body), res);
    }

    return http.createServer(async (req, res) => {
        try {
            let path = req.url.split('?')[0];
            if (path.startsWith(PREFIX + '/')) path = path.slice(PREFIX.length);
            const reading = req.method === 'GET' || req.method === 'HEAD';

            if (path === '/health' && reading) return json(res, 200, { ok: true });
            if (path === '/album' && req.method === 'POST') return await album(req, res);
            const parts = path.split('/');
            if (parts[1] === 'photo' && parts.length === 6 && reading) return await photo(req, res, parts.slice(2));

            return json(res, 404, { error: 'Not found' });
        } catch (error) {
            if (res.destroyed) return; // the visitor left
            console.error(new Date().toISOString(), error instanceof ImmichError ? error.message : error);
            // Details stay in the NAS's log
            if (res.headersSent) res.destroy();
            else json(res, 502, { error: 'Immich is not available' });
        }
    });
}

// ---- "check": tells whether everything is set up, and which photos an album would show ----

async function check(immich, title, from, to) {
    const ok = (text) => console.log(`OK    ${text}`);
    const fail = (text) => {
        console.log(`FAIL  ${text}`);
        process.exitCode = 1;
    };

    try {
        const version = await immich.version();
        ok(`Immich answers (version ${version.major}.${version.minor}.${version.patch})`);
        if (version.major < 4) fail('This program needs Immich 4 or newer');
    } catch (error) {
        return fail(error.message);
    }

    let albums;
    try {
        albums = await immich.listAlbums();
        ok(`The key can read the albums (${albums.length} found)`);
    } catch (error) {
        return fail(`${error.message}\n      The key needs the permission album.read`);
    }
    if (!title) return console.log('\nTo try an album:  sudo docker exec album-photos node server.mjs check "Album title"');

    const { status, album } = await immich.album({ title, from, to });
    if (status === 'several_albums') return fail(`Several Immich albums are called "${title}": give the dates too, e.g. check "${title}" 2025-08-01 2025-08-08`);
    if (!album) {
        const near = albums.map((other) => other.albumName).filter((name) => plainTitle(name).includes(plainTitle(title).split(' ')[0])).slice(0, 8);
        return fail(`No Immich album is called "${title}"${near.length ? `. Similar ones: ${near.join(' | ')}` : ''}`);
    }
    ok(`Album found: "${album.albumName}" (${album.assetCount} photos and videos)`);

    let photos;
    try {
        photos = await immich.randomPhotos(album.id, 12);
    } catch (error) {
        return fail(`${error.message}\n      The key needs the permission asset.read`);
    }
    if (!photos.length) return fail('This album has no photos to show (only videos, screenshots or archived photos)');
    ok(`${photos.length} random photos picked: ${photos.map((photo) => photo.originalFileName).join(', ')}`);

    try {
        const image = await immich.image(photos[0].id, 'preview');
        ok(`A photo can be opened (${Math.round((await image.arrayBuffer()).byteLength / 1024)} KB)`);
    } catch (error) {
        fail(`${error.message}\n      The key needs the permission asset.view`);
    }
}

if (process.argv[1] && import.meta.url === pathToFileURL(process.argv[1]).href) {
    const { IMMICH_URL = 'http://immich_server:2283', IMMICH_API_KEY, SITE_SECRET, PORT = '3001' } = process.env;
    if (!IMMICH_API_KEY || !SITE_SECRET || SITE_SECRET.length < 32) {
        console.error('IMMICH_API_KEY or SITE_SECRET is missing in .env (SITE_SECRET: at least 32 characters). Run setup.sh');
        process.exit(1);
    }
    const immich = createImmich({ url: IMMICH_URL, key: IMMICH_API_KEY });

    if (process.argv[2] === 'check') {
        await check(immich, ...process.argv.slice(3));
    } else {
        const server = createApp({ immich, secret: SITE_SECRET }).listen(Number(PORT), () => console.log(`Album photos ready on port ${PORT}`));
        for (const signal of ['SIGTERM', 'SIGINT']) {
            process.on(signal, () => {
                server.close(() => process.exit(0));
                server.closeAllConnections();
            });
        }
    }
}
