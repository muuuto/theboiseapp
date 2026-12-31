<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { ChevronLeft, ChevronRight, Images, Pause, Play, Shuffle } from 'lucide-vue-next';
import { request } from '../http.js';
import { t } from '../i18n.js';

// A few random photos of the album, loaded from the NAS when the page is scrolled near them.
// NAS off, or no photos: nothing shows (admins read why, to fix it)
const props = defineProps({
    albumId: { type: Number, required: true },
    title: { type: String, required: true },
});

const SLIDE_MS = 5000;
const root = ref(null);
const photos = ref([]);
const status = ref(null); // only admins get it
const index = ref(0);
const loaded = ref(new Set()); // previews ready to show
const loading = ref(false);
const paused = ref(window.matchMedia?.('(prefers-reduced-motion: reduce)').matches ?? false);
const holding = ref(false); // mouse over it, or a finger down
let onScreen = false;
let timer = null;
let alive = true;

const current = computed(() => photos.value[index.value]);
// Only the photo on screen and the next one are downloaded: the NAS is on a home connection
const nextIndex = computed(() => (index.value + 1) % photos.value.length);

const problems = {
    no_album: () => t('Immich has no album with this title: set the right one in "Immich title", in the album form.'),
    several_albums: () => t('Several Immich albums have this title and similar dates.'),
    no_photos: () => t('The Immich album has no photos to show.'),
    offline: () => t("The NAS isn't answering."),
    error: () => t("The NAS refused the request: check NAS_PHOTOS_SECRET in the site's .env."),
};

async function load() {
    if (loading.value) return;
    loading.value = true;
    try {
        const answer = await request('GET', `/listings/${props.albumId}/photos`);
        if (!alive) return;
        status.value = answer.status ?? null;
        // Shuffling while the NAS is off keeps the photos already there
        if (answer.photos.length || !photos.value.length) {
            photos.value = answer.photos;
            loaded.value = new Set();
            index.value = 0;
        }
    } catch {
        // Not reachable: the page stays as it is
    } finally {
        loading.value = false;
    }
}

function go(step) {
    if (photos.value.length) index.value = (index.value + step + photos.value.length) % photos.value.length;
    restart();
}

// Moves on only while it's on screen, and only once the next photo is ready
function restart() {
    clearInterval(timer);
    timer = setInterval(() => {
        const ready = photos.value.length > 1 && loaded.value.has(photos.value[nextIndex.value].preview);
        if (onScreen && !paused.value && !holding.value && !document.hidden && ready) index.value = nextIndex.value;
    }, SLIDE_MS);
}

function isReady(photo) {
    loaded.value = new Set(loaded.value).add(photo.preview);
}

// A photo that doesn't open leaves the slideshow
function isBroken(photo) {
    const at = photos.value.indexOf(photo);
    if (at === -1) return;
    photos.value = photos.value.filter((other) => other !== photo);
    if (at < index.value || index.value >= photos.value.length) index.value = Math.max(0, index.value - 1);
}

// Swipe on phones
let touchX = null;
function touchStart(event) {
    touchX = event.touches[0].clientX;
    holding.value = true;
}
function touchEnd(event) {
    const moved = touchX === null ? 0 : event.changedTouches[0].clientX - touchX;
    if (Math.abs(moved) > 40) go(moved < 0 ? 1 : -1);
    touchX = null;
    holding.value = false;
}

let near = null;
let visible = null;
onMounted(() => {
    near = new IntersectionObserver(([entry]) => {
        if (!entry.isIntersecting) return;
        near.disconnect();
        load();
    }, { rootMargin: '600px' });
    near.observe(root.value);
    visible = new IntersectionObserver(([entry]) => (onScreen = entry.isIntersecting), { threshold: 0.3 });
    visible.observe(root.value);
    restart();
});
onBeforeUnmount(() => {
    alive = false;
    near?.disconnect();
    visible?.disconnect();
    clearInterval(timer);
});

const buttonClass = 'flex size-9 items-center justify-center rounded-full bg-black/45 text-white backdrop-blur transition hover:bg-black/70 focus-visible:outline-2 focus-visible:outline-white';
</script>

<template>
    <!-- While there's nothing to show it takes no space (-mt-6 cancels the gap of the column) -->
    <section ref="root" :class="photos.length ? 'space-y-3' : status && problems[status] ? '' : '-mt-6 h-0'">
        <template v-if="photos.length">
            <div class="flex items-center gap-2">
                <h2 class="flex items-center gap-2 text-lg font-bold"><Images class="size-5 text-accent" /> {{ t('A few photos') }}</h2>
                <button
                    type="button"
                    :disabled="loading"
                    class="ml-auto inline-flex items-center gap-1.5 rounded-xl px-2.5 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-200/60 disabled:opacity-50 dark:text-slate-300 dark:hover:bg-slate-800"
                    @click="load"
                >
                    <Shuffle class="size-4" :class="loading && 'animate-pulse'" /> {{ t('Other photos') }}
                </button>
            </div>

            <div
                role="group"
                aria-roledescription="carousel"
                :aria-label="t('A few photos')"
                tabindex="0"
                class="relative aspect-[4/3] touch-pan-y select-none overflow-hidden rounded-3xl bg-slate-900 shadow-sm sm:aspect-[3/2]"
                @keydown.left.prevent="go(-1)"
                @keydown.right.prevent="go(1)"
                @pointerenter="$event.pointerType === 'mouse' && (holding = true)"
                @pointerleave="$event.pointerType === 'mouse' && (holding = false)"
                @touchstart.passive="touchStart"
                @touchend.passive="touchEnd"
                @touchcancel.passive="holding = false"
            >
                <template v-for="(photo, at) in photos" :key="photo.preview">
                    <div
                        v-if="at === index || at === nextIndex || loaded.has(photo.preview)"
                        class="absolute inset-0 transition-opacity duration-700 motion-reduce:transition-none"
                        :class="at === index ? 'opacity-100' : 'pointer-events-none opacity-0'"
                        :aria-hidden="at !== index"
                    >
                        <!-- The small copy, blurred, fills the sides and stands in until the photo is ready -->
                        <img :src="photo.thumbnail" alt="" draggable="false" class="absolute inset-0 size-full scale-110 object-cover opacity-60 blur-xl" />
                        <img
                            :src="photo.preview"
                            :alt="t('Photo :number of :title', { number: at + 1, title })"
                            draggable="false"
                            class="absolute inset-0 size-full object-contain transition-opacity duration-300"
                            :class="loaded.has(photo.preview) ? 'opacity-100' : 'opacity-0'"
                            @load="isReady(photo)"
                            @error="isBroken(photo)"
                        />
                    </div>
                </template>

                <template v-if="photos.length > 1">
                    <button type="button" :class="buttonClass" class="absolute left-3 top-1/2 -translate-y-1/2" @click="go(-1)">
                        <ChevronLeft class="size-5" /><span class="sr-only">{{ t('Previous photo') }}</span>
                    </button>
                    <button type="button" :class="buttonClass" class="absolute right-3 top-1/2 -translate-y-1/2" @click="go(1)">
                        <ChevronRight class="size-5" /><span class="sr-only">{{ t('Next photo') }}</span>
                    </button>
                    <div class="absolute inset-x-3 bottom-3 flex items-center justify-between">
                        <span class="rounded-full bg-black/45 px-2.5 py-1 text-xs font-semibold tabular-nums text-white backdrop-blur">{{ index + 1 }} / {{ photos.length }}</span>
                        <button type="button" :class="buttonClass" @click="paused = !paused">
                            <component :is="paused ? Play : Pause" class="size-4" /><span class="sr-only">{{ paused ? t('Play') : t('Pause') }}</span>
                        </button>
                    </div>
                </template>
            </div>
        </template>

        <!-- Admins only: the status never reaches the others -->
        <p v-else-if="status && problems[status]" class="flex items-center gap-2 rounded-2xl bg-sky-50 px-3 py-2 text-sm text-sky-800 dark:bg-sky-950/40 dark:text-sky-300">
            <Images class="size-4 shrink-0" /> <span>{{ t('Only admins see this: no slideshow here.') }} {{ problems[status]() }}</span>
        </p>
    </section>
</template>
