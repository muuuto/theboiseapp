<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import { ArrowLeft, ImagePlus, Link2, Loader2, Music, Plus, Search, Trash2, UserCog, X } from 'lucide-vue-next';
import { formatDate } from '../../time.js';
import LeafletMap from '../../components/LeafletMap.vue';
import RequiredMark from '../../components/RequiredMark.vue';
import RequiredNote from '../../components/RequiredNote.vue';
import RichTextEditor from '../../components/RichTextEditor.vue';
import AlbumTagsInput from '../../components/AlbumTagsInput.vue';
import PeoplePicker from '../../components/PeoplePicker.vue';
import { t, tc } from '../../i18n.js';

const props = defineProps({
    album: Object, // null when creating
    users: Array,
    tagLibrary: Array, // [{ name, aliases, userId }]
    // "Same trip": the albums this one is linked to, and the ones it could be (null before the migration)
    sameTrip: { type: Array, default: () => [] },
    linkable: { type: Array, default: null },
    // Admins only: different link/description for someone (the others never see this section)
    canPersonalize: Boolean,
    // Admins, on the albums posted by an admin: the album's title in Immich, for the NAS photos
    hasImmichTitle: Boolean,
    // Not admins: the poster is always in their own album
    alwaysIn: { type: Number, default: null },
    // Made from a planned trip: title, dates, place and people already filled in
    fromTrip: { type: Object, default: null },
});

const editing = computed(() => !!props.album);

// A new album can start with people already chosen (the poster, or the trip's): their tags too, as
// when they're chosen by hand (see "Tags linked to an account" below)
const startPeople = props.album?.people ?? props.fromTrip?.people ?? (props.alwaysIn ? [props.alwaysIn] : []);
const personTag = (id) => props.tagLibrary.find((item) => item.userId === id)?.name;

const form = useForm({
    title: props.album?.title ?? props.fromTrip?.title ?? '',
    dateFrom: props.album?.dateFrom ?? props.fromTrip?.dateFrom ?? '',
    dateTo: props.album?.dateTo ?? props.fromTrip?.dateTo ?? '',
    location: props.album?.location ?? props.fromTrip?.location ?? '',
    // Pins on the map: none, one or more (e.g. "Londra e Dublino")
    places: props.album?.places.map((place) => ({ ...place })) ?? [],
    albumLink: props.album?.albumLink ?? '',
    ...(props.hasImmichTitle ? { immichTitle: props.album?.immichTitle ?? '' } : {}),
    tags: props.album?.tags.filter((tag) => tag !== 'Youtube') ?? startPeople.map(personTag).filter(Boolean),
    newTags: [], // tags not in the library yet, confirmed after "did you mean?"
    sameTripAs: null, // another album of the same trip, linked on saving
    unlinkTrip: false, // leave the albums it's linked to
    description: props.album?.description ?? '',
    videoLinks: props.album?.videoLinks.length ? [...props.album.videoLinks] : [],
    people: startPeople,
    // Own photos link and/or description for some of the people (empty = the general one)
    personal: props.album?.personal.map((version) => ({ ...version })) ?? [],
    cover: null,
    // Optional audio clip: a new file replaces the current one, removeAudio drops it
    audio: null,
    audioTitle: props.album?.audio?.title ?? '',
    removeAudio: false,
    trip_id: props.fromTrip?.id ?? null,
});

// Place search on OpenStreetMap (on button press: their rules forbid search-as-you-type)
const placeQuery = ref('');
const results = ref([]);
const searching = ref(false);
const searchError = ref('');
async function searchPlace() {
    const query = (placeQuery.value || form.location).trim();
    if (!query) return;
    searching.value = true;
    searchError.value = '';
    try {
        const params = new URLSearchParams({ q: query, format: 'jsonv2', limit: '5', 'accept-language': 'it,en' });
        const response = await fetch(`https://nominatim.openstreetmap.org/search?${params}`);
        results.value = await response.json();
        if (!results.value.length) searchError.value = t('Nothing found: try a nearby town, or click on the map.');
    } catch {
        searchError.value = t('Search not available right now: click on the map instead.');
    } finally {
        searching.value = false;
    }
}
function addPlace(result) {
    form.places = [...form.places, {
        latitude: +(+result.lat).toFixed(7),
        longitude: +(+result.lon).toFixed(7),
        placeName: result.display_name.slice(0, 255),
    }];
    results.value = [];
    placeQuery.value = '';
}
function removePlace(index) {
    form.places = form.places.filter((_, position) => position !== index);
}

// Personal versions: only for people in the album, one each
const peopleInAlbum = computed(() => props.users.filter((user) => form.people.includes(user.id)));
const available = (current) => peopleInAlbum.value.filter((user) => user.id === current || !form.personal.some((version) => version.userId === user.id));
const canAddVersion = computed(() => form.personal.length < peopleInAlbum.value.length);
function addVersion() {
    const first = available(null)[0];
    if (first) form.personal.push({ userId: first.id, albumLink: '', description: '' });
}
// Someone removed from the album loses their version
watch(() => form.people, (people) => {
    form.personal = form.personal.filter((version) => people.includes(version.userId));
});

// Same trip: someone else's album of this trip. The ones with dates near this album's come first
const tripSearch = ref('');
// Already linked: the search opens only if they want to link one more
const tripPicker = ref(!props.sameTrip.length);
const chosenTrip = computed(() => props.linkable?.find((album) => album.id === form.sameTripAs) ?? null);
const tripMatches = computed(() => {
    const query = tripSearch.value.trim().toLowerCase();
    const day = form.dateFrom ? new Date(form.dateFrom).getTime() : null;
    return (props.linkable ?? [])
        .filter((album) => !query || album.title.toLowerCase().includes(query))
        .sort((a, b) => (day === null ? b.dateFrom.localeCompare(a.dateFrom) : Math.abs(new Date(a.dateFrom) - day) - Math.abs(new Date(b.dateFrom) - day)))
        .slice(0, query ? 8 : 4);
});
const tripDate = (album) => formatDate(album.dateFrom, { day: 'numeric', month: 'short', year: 'numeric' });

const peopleCount = computed(() => form.people.filter((id) => !props.users.find((user) => user.id === id)?.isDemo).length);

// Tags linked to an account: choosing the person adds their tag, and the tag adds the person.
// Removing the person removes their tag too (removing the tag keeps the person)
watch(() => [...form.people], (people, before = []) => {
    for (const id of people.filter((id) => !before.includes(id))) {
        const tag = personTag(id);
        if (tag && !form.tags.includes(tag)) form.tags = [...form.tags, tag];
    }
    for (const id of before.filter((id) => !people.includes(id))) {
        const tag = personTag(id);
        if (tag) form.tags = form.tags.filter((name) => name !== tag);
    }
});
watch(() => [...form.tags], (tags, before = []) => {
    for (const name of tags.filter((name) => !before.includes(name))) {
        const userId = props.tagLibrary.find((item) => item.name === name)?.userId;
        if (userId && props.users.some((user) => user.id === userId) && !form.people.includes(userId)) form.people = [...form.people, userId];
    }
});

// Cover preview before uploading
const coverPreview = ref(props.album?.cover ?? null);
function onCover(event) {
    const file = event.target.files[0];
    form.cover = file ?? null;
    if (file) coverPreview.value = URL.createObjectURL(file);
}

// Audio: refused here when too big, so a 20 MB song isn't uploaded just to be refused
const AUDIO_MAX_BYTES = 5 * 1024 * 1024;
// The extensions too: iPhones grey out files like WhatsApp's .opus with "audio/*" alone
const AUDIO_ACCEPT = 'audio/*,.mp3,.m4a,.aac,.ogg,.oga,.opus,.wav';
const audioInput = ref(null);
const currentAudio = computed(() => props.album?.audio && !form.removeAudio && !form.audio);
// The title last written from a file name: picking another file replaces it, a typed one stays
let autoTitle = props.album?.audio?.title ?? '';
function onAudio(event) {
    const file = event.target.files[0];
    if (!file) return;
    if (file.size > AUDIO_MAX_BYTES) {
        event.target.value = '';
        form.setError('audio', t('This audio is bigger than 5 MB: try a lower-quality version.'));
        return;
    }
    form.clearErrors('audio');
    form.audio = file;
    form.removeAudio = false;
    // The file name as the title, unless they wrote one themselves
    if (!form.audioTitle || form.audioTitle === autoTitle) form.audioTitle = autoTitle = file.name.replace(/\.[^.]+$/, '');
}
// Changed their mind about the file they picked: nothing new is uploaded, the current audio stays
function clearAudio() {
    form.audio = null;
    if (audioInput.value) audioInput.value.value = '';
    form.audioTitle = autoTitle = props.album?.audio?.title ?? '';
    form.clearErrors('audio');
}

function submit() {
    const options = { forceFormData: true, preserveScroll: true };
    if (editing.value) {
        // Files can't travel in a PUT: POST with _method
        form.transform((data) => ({ ...data, _method: 'put' })).post(`/listings/${props.album.id}`, options);
    } else {
        form.post('/listings', options);
    }
}

const inputClass = 'h-11 w-full rounded-xl border-0 bg-white px-3 ring-1 ring-slate-200 focus:ring-2 focus:ring-accent focus:outline-none dark:bg-slate-900 dark:ring-slate-700';
const labelClass = 'mb-1.5 block text-sm font-semibold';
</script>

<template>
    <Head :title="editing ? t('Edit :title', { title: album.title }) : t('New album')" />

    <Link :href="editing ? `/listings/${album.id}` : '/'" class="mb-4 inline-flex items-center gap-1.5 rounded-xl px-2 py-1.5 text-sm font-medium text-slate-600 hover:bg-slate-200/60 dark:text-slate-300 dark:hover:bg-slate-800">
        <ArrowLeft class="size-4" /> {{ editing ? t('Back to the album') : t('Albums') }}
    </Link>

    <h1 class="mb-6 text-3xl font-extrabold tracking-tight">{{ editing ? t('Edit album') : t('New album') }}</h1>
    <p v-if="fromTrip" class="-mt-4 mb-6 rounded-2xl bg-teal-50 px-4 py-3 text-sm text-teal-800 dark:bg-teal-950/40 dark:text-teal-300">
        ✈️ {{ t('From the trip :title: title, dates, place and people are filled in. Add the photos link, a preview photo and a description.', { title: fromTrip.title }) }}
    </p>

    <form class="grid grid-cols-1 gap-6 lg:grid-cols-[minmax(0,1fr)_24rem]" @submit.prevent="submit">
        <div class="min-w-0 space-y-6">
            <section class="space-y-4 rounded-3xl bg-white p-5 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <div>
                    <label for="title" :class="labelClass">{{ t('Title') }}<RequiredMark /></label>
                    <input id="title" v-model="form.title" type="text" :placeholder="t('Example: Vacanzeyney in Toscania')" :class="inputClass" />
                    <p v-if="form.errors.title" class="mt-1 text-sm text-red-600">{{ form.errors.title }}</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="dateFrom" :class="labelClass">{{ t('From') }}<RequiredMark /></label>
                        <input id="dateFrom" v-model="form.dateFrom" type="date" :class="inputClass" />
                        <p v-if="form.errors.dateFrom" class="mt-1 text-sm text-red-600">{{ form.errors.dateFrom }}</p>
                    </div>
                    <div>
                        <label for="dateTo" :class="labelClass">{{ t('To') }}<RequiredMark /></label>
                        <input id="dateTo" v-model="form.dateTo" type="date" :min="form.dateFrom" :class="inputClass" />
                        <p v-if="form.errors.dateTo" class="mt-1 text-sm text-red-600">{{ form.errors.dateTo }}</p>
                    </div>
                </div>
                <div>
                    <label for="albumLink" :class="labelClass">{{ t('Photos link') }}</label>
                    <input id="albumLink" v-model="form.albumLink" type="url" :placeholder="t('Shared album link: Google Photos, Drive, Amazon Photos…')" :class="inputClass" />
                    <p v-if="form.errors.albumLink" class="mt-1 text-sm text-red-600">{{ form.errors.albumLink }}</p>
                    <p v-else class="mt-1 text-xs text-slate-500">{{ t('The photos link, a video below, or both: at least one.') }}</p>
                </div>
                <div v-if="hasImmichTitle">
                    <label for="immichTitle" :class="labelClass">{{ t('Immich title') }} <span class="font-normal text-slate-500">{{ t('(optional)') }}</span></label>
                    <input id="immichTitle" v-model="form.immichTitle" type="text" maxlength="255" :placeholder="form.title" :class="inputClass" />
                    <p v-if="form.errors.immichTitle" class="mt-1 text-sm text-red-600">{{ form.errors.immichTitle }}</p>
                    <p v-else class="mt-1 text-xs text-slate-500">{{ t('The Immich album the slideshow and the emails take photos from. Everyone in this album can see them. Empty: the one with the same title.') }}</p>
                </div>
                <div>
                    <span :class="labelClass">{{ t('Tags') }}<RequiredMark /></span>
                    <AlbumTagsInput v-model="form.tags" v-model:confirmed="form.newTags" :library="tagLibrary" />
                    <!-- Everyone in the album is tagged (the demo account doesn't count) -->
                    <p v-if="peopleCount && form.tags.length < peopleCount" class="mt-1 text-xs text-amber-700 dark:text-amber-400">
                        {{ tc(':count person in the album: tag everyone (:tags so far).|:count people in the album: at least :count tags (:tags so far).', peopleCount, { tags: form.tags.length }) }}
                    </p>
                    <p v-if="form.errors.tags" class="mt-1 text-sm text-red-600">{{ form.errors.tags }}</p>
                </div>
            </section>

            <section class="space-y-2">
                <span :class="labelClass">{{ t('Description') }}<RequiredMark /></span>
                <RichTextEditor v-model="form.description" />
                <p v-if="form.errors.description" class="text-sm text-red-600">{{ form.errors.description }}</p>
            </section>

            <section class="space-y-2">
                <span :class="labelClass">{{ t('People in the album') }}<RequiredMark /></span>
                <p v-if="alwaysIn" class="text-xs text-slate-500">{{ t("You're always in the albums you post.") }}</p>
                <PeoplePicker v-model="form.people" :users="users" />
                <p v-if="form.errors.people" class="text-sm text-red-600">{{ form.errors.people }}</p>
            </section>

            <!-- Same trip: link someone else's album of this trip -->
            <section v-if="linkable" class="space-y-2">
                <span :class="labelClass" class="flex items-center gap-1.5"><Link2 class="size-4 text-accent" /> {{ t('Same trip') }}</span>
                <p class="text-xs text-slate-500">{{ t('Someone else posted photos of this trip? Link their album: everyone in both sees them side by side.') }}</p>

                <!-- Already linked -->
                <div v-if="sameTrip.length" class="space-y-2 rounded-2xl bg-white p-3 ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                    <div v-for="album in sameTrip" :key="album.id" class="flex items-center gap-3" :class="form.unlinkTrip && 'opacity-40'">
                        <img :src="album.cover" alt="" class="size-10 shrink-0 rounded-lg object-cover" />
                        <span class="min-w-0 flex-1">
                            <span class="block truncate text-sm font-semibold">{{ album.title }}</span>
                            <span class="block truncate text-xs text-slate-500">{{ tripDate(album) }}<template v-if="album.postedBy"> · {{ t('Posted by :name', { name: album.postedBy }) }}</template></span>
                        </span>
                    </div>
                    <p v-if="form.unlinkTrip" class="flex flex-wrap items-center gap-2 text-sm text-amber-700 dark:text-amber-400">
                        {{ t('Unlinked when you save.') }}
                        <button type="button" class="font-semibold underline" @click="form.unlinkTrip = false">{{ t('Undo') }}</button>
                    </p>
                    <button v-else type="button" class="text-sm font-semibold text-slate-500 hover:text-red-600" @click="form.unlinkTrip = true">{{ t('Unlink') }}</button>
                </div>

                <!-- Chosen: linked on saving -->
                <div v-if="chosenTrip" class="flex items-center gap-3 rounded-2xl bg-teal-50 p-3 ring-1 ring-teal-200 dark:bg-teal-950/40 dark:ring-teal-900">
                    <img :src="chosenTrip.cover" alt="" class="size-10 shrink-0 rounded-lg object-cover" />
                    <span class="min-w-0 flex-1">
                        <span class="block truncate text-sm font-semibold">{{ chosenTrip.title }}</span>
                        <span class="block truncate text-xs text-slate-600 dark:text-slate-300">{{ t('Linked when you save') }} · {{ tripDate(chosenTrip) }}</span>
                    </span>
                    <button type="button" class="rounded-lg p-1.5 text-slate-500 hover:bg-white dark:hover:bg-slate-800" :aria-label="t('Remove')" @click="form.sameTripAs = null"><X class="size-4" /></button>
                </div>

                <button v-else-if="!tripPicker" type="button" class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-semibold ring-1 ring-slate-200 hover:bg-white dark:ring-slate-700 dark:hover:bg-slate-900" @click="tripPicker = true">
                    <Plus class="size-4" /> {{ t('Link one more album') }}
                </button>

                <!-- Pick one -->
                <div v-else class="space-y-1 rounded-2xl bg-white p-3 ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                    <label class="relative block">
                        <Search class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-slate-400" />
                        <input v-model="tripSearch" type="search" :placeholder="t('Search albums')" :class="inputClass" class="pl-9" />
                    </label>
                    <p v-if="!tripSearch.trim() && form.dateFrom" class="px-1 pt-1 text-xs text-slate-500">{{ t('Albums with dates near this one:') }}</p>
                    <ul>
                        <li v-for="album in tripMatches" :key="album.id">
                            <button type="button" class="flex w-full items-center gap-3 rounded-xl px-1 py-1.5 text-left hover:bg-slate-50 dark:hover:bg-slate-800" @click="form.sameTripAs = album.id; tripSearch = ''">
                                <img :src="album.cover" alt="" class="size-10 shrink-0 rounded-lg object-cover" />
                                <span class="min-w-0 flex-1">
                                    <span class="block truncate text-sm font-semibold">{{ album.title }}</span>
                                    <span class="block truncate text-xs text-slate-500">{{ tripDate(album) }}<template v-if="album.postedBy"> · {{ t('Posted by :name', { name: album.postedBy }) }}</template></span>
                                </span>
                                <Plus class="size-4 shrink-0 text-accent" />
                            </button>
                        </li>
                    </ul>
                    <p v-if="!tripMatches.length" class="px-1 py-2 text-sm text-slate-500">{{ t('No albums found.') }}</p>
                </div>
            </section>

            <section v-if="canPersonalize" class="space-y-3">
                <div>
                    <span :class="labelClass">{{ t('Different version for someone') }} <span class="font-normal text-slate-500">{{ t('(optional)') }}</span></span>
                    <p class="text-xs text-slate-500">
                        {{ t('These people see their own photos link and/or description instead of the general ones. Leave a field empty to keep the general one.') }}
                    </p>
                </div>

                <div
                    v-for="(version, index) in form.personal"
                    :key="index"
                    class="space-y-3 rounded-3xl bg-white p-4 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800"
                >
                    <div class="flex items-center gap-2">
                        <UserCog class="size-5 shrink-0 text-accent" />
                        <select v-model="version.userId" class="h-10 flex-1 rounded-xl border-0 bg-white px-3 text-sm font-semibold ring-1 ring-slate-200 dark:bg-slate-950 dark:ring-slate-700">
                            <option v-for="user in available(version.userId)" :key="user.id" :value="user.id">{{ user.name }}{{ user.isDemo ? ' ' + t('(demo, for recruiters)') : '' }}</option>
                        </select>
                        <button type="button" class="rounded-lg p-2 text-slate-400 hover:bg-red-50 hover:text-red-600 dark:hover:bg-red-950/40" @click="form.personal.splice(index, 1)">
                            <Trash2 class="size-4" /><span class="sr-only">{{ t('Remove this version') }}</span>
                        </button>
                    </div>
                    <div>
                        <span class="mb-1 block text-xs font-semibold">{{ t('Their photos link') }}</span>
                        <input v-model="version.albumLink" type="url" :placeholder="form.albumLink || 'https://...'" :class="inputClass" />
                        <p v-if="form.errors[`personal.${index}.albumLink`]" class="mt-1 text-sm text-red-600">{{ form.errors[`personal.${index}.albumLink`] }}</p>
                    </div>
                    <div>
                        <span class="mb-1 block text-xs font-semibold">{{ t('Their description') }}</span>
                        <RichTextEditor v-model="version.description" />
                    </div>
                </div>

                <button
                    type="button"
                    class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-medium ring-1 ring-slate-200 hover:bg-white disabled:opacity-40 dark:ring-slate-700 dark:hover:bg-slate-900"
                    :disabled="!canAddVersion"
                    @click="addVersion"
                >
                    <Plus class="size-4" /> {{ t('Add a version for someone') }}
                </button>
                <p v-if="!form.people.length" class="text-xs text-slate-500">{{ t('Choose the people in the album first.') }}</p>
            </section>

            <section class="space-y-2">
                <span :class="labelClass">{{ t('Videos (YouTube links are shown as players)') }}</span>
                <div v-for="(link, index) in form.videoLinks" :key="index" class="flex gap-2">
                    <input v-model="form.videoLinks[index]" type="url" placeholder="https://youtu.be/..." :class="inputClass" />
                    <button type="button" class="rounded-xl px-3 text-slate-500 ring-1 ring-slate-200 hover:text-red-600 dark:ring-slate-700" @click="form.videoLinks.splice(index, 1)">
                        <Trash2 class="size-4" /><span class="sr-only">{{ t('Remove video') }}</span>
                    </button>
                </div>
                <p v-for="(message, key) in form.errors" v-show="key.startsWith('videoLinks')" :key="key" class="text-sm text-red-600">{{ message }}</p>
                <button type="button" class="inline-flex items-center gap-1.5 rounded-xl px-3 py-2 text-sm font-medium ring-1 ring-slate-200 hover:bg-white dark:ring-slate-700 dark:hover:bg-slate-900" @click="form.videoLinks.push('')">
                    <Plus class="size-4" /> {{ t('Add a video') }}
                </button>
            </section>
        </div>

        <!-- Right column: cover and location -->
        <div class="space-y-6">
            <section class="space-y-3 rounded-3xl bg-white p-5 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <span :class="labelClass">{{ t('Cover photo') }}<RequiredMark v-if="!album?.cover" /></span>
                <label class="block cursor-pointer overflow-hidden rounded-2xl bg-slate-100 ring-1 ring-slate-200 transition hover:ring-accent dark:bg-slate-800 dark:ring-slate-700">
                    <img v-if="coverPreview" :src="coverPreview" alt="" class="max-h-72 w-full object-contain" />
                    <span v-else class="flex h-40 flex-col items-center justify-center gap-2 text-sm text-slate-500">
                        <ImagePlus class="size-8" /> {{ t('Choose a photo') }}
                    </span>
                    <input type="file" accept="image/jpeg,image/png,image/webp" class="sr-only" @change="onCover" />
                </label>
                <p class="text-xs text-slate-500">{{ t('Any photo from the phone is fine: the site resizes it and keeps its shape.') }}</p>
                <p v-if="form.errors.cover" class="text-sm text-red-600">{{ form.errors.cover }}</p>
            </section>

            <!-- Optional audio: a song or something recorded there, plays only when someone presses play -->
            <section class="space-y-3 rounded-3xl bg-white p-5 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <span :class="labelClass">{{ t('Audio') }} <span class="font-normal text-slate-500">{{ t('(optional)') }}</span></span>
                <div v-if="currentAudio" class="space-y-2 rounded-2xl bg-slate-50 p-3 ring-1 ring-slate-200 dark:bg-slate-800 dark:ring-slate-700">
                    <p class="flex items-center gap-2 text-sm font-medium"><Music class="size-4 shrink-0 text-accent" /><span class="min-w-0 truncate">{{ album.audio.title }}</span></p>
                    <audio controls preload="none" :src="album.audio.url" class="w-full" />
                    <button type="button" class="inline-flex items-center gap-1.5 text-sm font-medium text-red-600 hover:underline" @click="form.removeAudio = true">
                        <Trash2 class="size-4" /> {{ t('Remove') }}
                    </button>
                </div>
                <p v-else-if="form.removeAudio" class="flex items-center justify-between gap-2 rounded-2xl bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:bg-amber-950/40 dark:text-amber-300">
                    {{ t('The audio is removed when you save.') }}
                    <button type="button" class="shrink-0 font-semibold underline" @click="form.removeAudio = false">{{ t('Undo') }}</button>
                </p>
                <div class="flex items-center gap-2">
                    <label class="flex min-w-0 flex-1 cursor-pointer items-center gap-3 rounded-2xl bg-slate-100 px-4 py-3 text-sm ring-1 ring-slate-200 transition hover:ring-accent dark:bg-slate-800 dark:ring-slate-700">
                        <Music class="size-5 shrink-0 text-slate-500" />
                        <span class="min-w-0 truncate">{{ form.audio ? form.audio.name : (currentAudio ? t('Replace the audio') : t('Choose an audio file')) }}</span>
                        <input ref="audioInput" type="file" :accept="AUDIO_ACCEPT" class="sr-only" @change="onAudio" />
                    </label>
                    <!-- Picked by mistake: back to the current audio (editing) or to none (new album) -->
                    <button
                        v-if="form.audio"
                        type="button"
                        class="grid size-11 shrink-0 place-items-center rounded-2xl text-slate-500 ring-1 ring-slate-200 transition hover:bg-slate-50 hover:text-red-600 dark:ring-slate-700 dark:hover:bg-slate-800"
                        :aria-label="album?.audio ? t('Undo') : t('Remove')"
                        :title="album?.audio ? t('Undo') : t('Remove')"
                        @click="clearAudio"
                    >
                        <X class="size-5" />
                    </button>
                </div>
                <div v-if="currentAudio || form.audio">
                    <label for="audioTitle" :class="labelClass">{{ t('Title') }}</label>
                    <input id="audioTitle" v-model="form.audioTitle" type="text" maxlength="150" :placeholder="t('Example: Campfire, second night')" :class="inputClass" />
                    <p v-if="form.errors.audioTitle" class="mt-1 text-sm text-red-600">{{ form.errors.audioTitle }}</p>
                </div>
                <p class="text-xs text-slate-500">{{ t('A song or something recorded there, up to 5 MB. It plays only when someone presses play.') }}</p>
                <p v-if="form.errors.audio" class="text-sm text-red-600">{{ form.errors.audio }}</p>
            </section>

            <section class="space-y-3 rounded-3xl bg-white p-5 shadow-sm ring-1 ring-slate-200 dark:bg-slate-900 dark:ring-slate-800">
                <div>
                    <label for="location" :class="labelClass">{{ t('Location label') }}<RequiredMark /></label>
                    <input id="location" v-model="form.location" type="text" :placeholder="t('Example: Terrazzina theboise, Pineta BZ')" :class="inputClass" />
                    <p class="mt-1 text-xs text-slate-500">{{ t('Shown on the album, write it however you like.') }}</p>
                    <p v-if="form.errors.location" class="mt-1 text-sm text-red-600">{{ form.errors.location }}</p>
                </div>

                <div>
                    <span :class="labelClass">{{ t('Places on the map') }} <span class="font-normal text-slate-500">{{ t('(optional, one or more)') }}</span></span>
                    <div class="flex gap-2">
                        <input
                            v-model="placeQuery"
                            type="search"
                            :placeholder="form.location || t('Search a place')"
                            :class="inputClass"
                            @keydown.enter.prevent="searchPlace"
                        />
                        <button type="button" class="rounded-xl bg-accent px-3 text-white hover:bg-teal-700" :disabled="searching" @click="searchPlace">
                            <Loader2 v-if="searching" class="size-4 animate-spin" />
                            <Search v-else class="size-4" />
                            <span class="sr-only">{{ t('Search') }}</span>
                        </button>
                    </div>
                    <p v-if="searchError" class="mt-1 text-sm text-slate-500">{{ searchError }}</p>
                    <ul v-if="results.length" class="mt-2 overflow-hidden rounded-xl ring-1 ring-slate-200 dark:ring-slate-700">
                        <li v-for="result in results" :key="result.place_id">
                            <button type="button" class="flex w-full items-start gap-2 px-3 py-2 text-left text-sm hover:bg-slate-100 dark:hover:bg-slate-800" @click="addPlace(result)">
                                <Plus class="mt-0.5 size-4 shrink-0 text-accent" /> {{ result.display_name }}
                            </button>
                        </li>
                    </ul>
                </div>

                <LeafletMap v-model="form.places" picker class="h-64" />
                <p class="text-xs text-slate-500">{{ t('Click on the map to add a pin, drag a pin to move it.') }}</p>

                <ol v-if="form.places.length" class="space-y-2">
                    <li v-for="(place, index) in form.places" :key="index" class="flex items-start gap-2 rounded-xl bg-slate-50 p-3 text-sm dark:bg-slate-800">
                        <span class="flex size-5 shrink-0 items-center justify-center rounded-full bg-brand text-xs font-bold text-white">{{ index + 1 }}</span>
                        <div class="min-w-0 flex-1">
                            <p v-if="place.placeName" class="truncate">{{ place.placeName }}</p>
                            <p class="text-xs text-slate-500">{{ place.latitude }}, {{ place.longitude }}</p>
                            <p v-if="place.suggested" class="mt-1 text-xs font-medium text-amber-600">
                                {{ t('Guessed from the location text: saving the album confirms it.') }}
                            </p>
                        </div>
                        <button type="button" class="rounded-lg p-1 text-slate-400 hover:text-red-600" @click="removePlace(index)">
                            <X class="size-4" /><span class="sr-only">{{ t('Remove this place') }}</span>
                        </button>
                    </li>
                </ol>
                <p v-for="(message, key) in form.errors" v-show="key.startsWith('places')" :key="key" class="text-sm text-red-600">{{ message }}</p>
            </section>

            <RequiredNote class="text-center" />
            <button
                type="submit"
                class="flex w-full items-center justify-center gap-2 rounded-2xl bg-brand px-4 py-3 font-semibold text-white shadow-sm transition hover:bg-brand-dark disabled:opacity-50"
                :disabled="form.processing"
            >
                <Loader2 v-if="form.processing" class="size-5 animate-spin" />
                {{ editing ? t('Save changes') : t('Create album') }}
            </button>
            <p v-if="Object.keys(form.errors).length" class="text-center text-sm text-red-600">{{ t('Some fields need a look: see the messages above.') }}</p>
        </div>
    </form>
</template>
