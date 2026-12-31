# Album photos: random photos from Immich on theboise.it

A small program that runs on the NAS, between the website and Immich. The website asks it for a few
random photos of an album (by title): a slideshow at the end of the album page, and three small ones
under the cover in the *new album* and *on this day* emails.

- Immich stays private. Its key stays on the NAS, in `.env` in this folder.
- Only the photos picked go out, resized by Immich, through links that stop working after 6 hours.
- The website stores no photos. The three in an email are inside the email itself.
- Only for albums posted by an admin. If the NAS is off there are no extra photos, and the page and
  the emails work as always.

## 1. Immich key

In Immich: your picture (top right) → **Account Settings** → **API Keys** → **New API Key**.
Name it `theboise` and tick only these permissions:

- `album.read` (find the album by its title)
- `asset.read` (pick random photos)
- `asset.view` (open the resized photos)

Copy the key: Immich shows it once. It only goes into step 2, never into a chat or git.

## 2. Install on the NAS

From the PC, in the project folder:

```bash
scp -O -r nas/album-photos matte@nas:/volume2/docker/stacks/nas-stacks/
```

Then on the NAS (`ssh matte@nas`):

```bash
cd /volume2/docker/stacks/nas-stacks/album-photos
sudo bash setup.sh
```

It asks for the Immich key (you don't see it while pasting), starts the container and checks that
Immich answers. Then try an album, with its title:

```bash
sudo docker exec album-photos node server.mjs check "Album title"
```

Every line must start with `OK`. If the title is wrong it lists the similar ones.

## 3. Public address

Tailscale Funnel already publishes the shared Immich links. This adds `/album-photos` next to them:

```bash
sudo docker exec tailscale tailscale funnel --bg --set-path /album-photos 3001
sudo docker exec tailscale tailscale funnel status
```

The status must show both `/` (port 3000, as before) and `/album-photos` (port 3001), and the public
address `https://nas.<something>.ts.net`. Open `https://nas.<something>.ts.net/album-photos/health`
from the phone with the Wi-Fi off: it must answer `{"ok":true}`.

## 4. Website

In the `.env` of the website:

```
NAS_PHOTOS_URL=https://nas.<something>.ts.net/album-photos
NAS_PHOTOS_SECRET=<the SITE_SECRET of the NAS>
NAS_PHOTOS_ALBUMS=<album number, to try it on one album>
```

- The secret is on the NAS: `sudo grep SITE_SECRET .env` in this folder.
- The album number is the one in its address: `/listings/123` → `123`. More than one: `12,15`.
  Empty = all the albums posted by admins.
- `NAS_PHOTOS_URL` empty = off.

When a slideshow is missing, admins see the reason on the album page.

## Good to know

- **Keep a photo out of the slideshow:** archive it in Immich. Archived, hidden and deleted photos,
  videos and screenshots are never picked.
- **Same title:** the title on the website and in Immich must be the same (capitals
  and extra spaces don't matter). If two Immich albums have the same title, the dates decide; if they
  can't, there is no slideshow.
- **New photos or a renamed album** can take up to 5 minutes to show.
- **Who sees it:** everyone who can open the album on the website, also with their own photos link.
  Not the demo account.
- **Another title in Immich:** write it in *Immich title*, in the album form on the website (admins
  only). Empty = the album's title. If Immich doesn't have it there are no photos: the album's title
  isn't tried.
- **Full and reduced version of an album:** everyone in the album sees the photos of the Immich album
  used, so it must be the reduced one: write its title in *Immich title*.
- Anyone who gets a photo link can open that photo until the link expires.

## Maintenance

```bash
sudo docker logs --tail 50 album-photos                 # errors, if any
sudo docker compose pull && sudo docker compose up -d   # update Node.js
```

- **Change the Immich key:** `sudo nano .env`, empty the `IMMICH_API_KEY=` line, run `sudo bash setup.sh`.
- **Change the secret:** the same with `SITE_SECRET=`, then put the new one in the website's `.env`.
- **Take it off the internet:**
  `sudo docker exec tailscale tailscale funnel --https=443 --set-path /album-photos off`
- **Remove it:** the line above, then `sudo docker compose down`, and delete the key in Immich.

## Tests

With Node.js: `node --test` in this folder. They use a stand-in Immich, not the real one.
