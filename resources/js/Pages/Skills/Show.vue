<script setup>
import { computed, ref } from 'vue';
import { router } from '@inertiajs/vue3';
import { ArrowLeftIcon, CheckIcon, ClipboardDocumentIcon } from '@heroicons/vue/20/solid';
import AppLayout from '@/Layouts/AppLayout.vue';
import UiBadge from '@/Components/UiBadge.vue';
import UiButton from '@/Components/UiButton.vue';
import ShareQr from '@/Components/ShareQr.vue';
import { languageNames, languageScope } from '@/library.js';

// A skill read in full, as a project in the chosen language gets it
const props = defineProps({
    skill: Object,
    language: String, // the variant shown
    variants: Array, // languages that can be switched between
    html: String, // the rendered instructions, without the frontmatter
    source: String, // SKILL.md as delivered
    from: String, // the catalog to go back to
    share: { type: Object, default: null }, // link and QR code; null while private
    link_key: { type: String, default: null }, // an unlisted skill opened by its link keeps the key
});

const view = ref('read');
const back = computed(() => `/${props.from}?language=${props.language}`);
const backLabel = computed(() => (props.from === 'skill-sets' ? 'Skill sets' : 'Skills'));
const keyed = computed(() => (props.link_key ? { key: props.link_key } : {}));
const switchTo = (language) => router.get(`/skills/${props.skill.id}`, { language, from: props.from, ...keyed.value }, { preserveScroll: true, preserveState: true, replace: true });

const copied = ref(false);
const copy = async () => {
    try {
        await navigator.clipboard.writeText(props.source);
        copied.value = true;
        setTimeout(() => (copied.value = false), 1500);
    } catch {
        // Clipboard unavailable: the Source view can still be selected and copied
        view.value = 'source';
    }
};
const fork = () => router.post(`/skills/${props.skill.id}/fork`, keyed.value);

const pill = (on) => on
    ? 'bg-white text-slate-900 shadow-sm ring-1 ring-slate-200 dark:bg-slate-800 dark:text-white dark:ring-slate-700'
    : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white';
</script>

<template>
    <Head :title="skill.name" />

    <AppLayout>
        <div class="flex flex-col gap-6">
            <Link :href="back" class="inline-flex w-fit items-center gap-1 text-sm text-slate-500 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white">
                <ArrowLeftIcon class="size-4" />{{ backLabel }}
            </Link>

            <header class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                <div class="min-w-0 max-w-[70ch]">
                    <h1 class="text-3xl font-bold tracking-tight text-slate-900 dark:text-white">{{ skill.name }}</h1>
                    <p v-if="skill.summary" class="mt-2 text-base text-slate-700 dark:text-slate-300">{{ skill.summary }}</p>
                    <div v-if="skill.tags?.length" class="mt-4 flex flex-wrap gap-2">
                        <Link v-for="tag in skill.tags" :key="tag.id" :href="`/skills?tag=${tag.key}`" class="rounded-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-600"><UiBadge class="hover:bg-slate-200 dark:hover:bg-slate-700">{{ tag.name }}</UiBadge></Link>
                    </div>
                </div>
                <div class="flex shrink-0 gap-2">
                    <UiButton v-if="skill.public_url" :href="skill.public_url" size="sm" variant="ghost">Public page</UiButton>
                    <Link v-if="skill.editable" :href="`/skills/${skill.id}/edit`"><UiButton size="sm" variant="outline">Edit</UiButton></Link>
                    <UiButton v-else size="sm" variant="outline" @click="fork">Copy and edit</UiButton>
                </div>
            </header>

            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 border-b border-slate-200 pb-3 dark:border-slate-800">
                <div role="radiogroup" aria-label="View" class="inline-flex gap-1 rounded-lg bg-slate-100 p-1 dark:bg-slate-900">
                    <button v-for="v in ['read', 'source']" :key="v" type="button" role="radio" :aria-checked="view === v" class="rounded-md px-3 py-1 text-sm font-medium transition" :class="pill(view === v)" @click="view = v">
                        {{ v === 'read' ? 'Read' : 'Source' }}
                    </button>
                </div>
                <!-- A skill with its own text per language shows the one a project in that language gets -->
                <div v-if="variants.length > 1" role="radiogroup" aria-label="Language" class="inline-flex gap-1 rounded-lg bg-slate-100 p-1 dark:bg-slate-900">
                    <button v-for="l in variants" :key="l" type="button" role="radio" :aria-checked="language === l" class="rounded-md px-3 py-1 text-sm font-medium transition" :class="pill(language === l)" @click="switchTo(l)">
                        {{ languageNames[l] }}
                    </button>
                </div>
                <span v-if="variants.length > 1" class="text-xs text-slate-500 dark:text-slate-400">{{ languageNames[language] }} project instructions</span>
                <span v-else class="text-xs text-slate-500 dark:text-slate-400">{{ languageScope(skill.language) }}</span>
                <button type="button" class="ml-auto inline-flex items-center gap-1 text-sm text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white" @click="copy">
                    <component :is="copied ? CheckIcon : ClipboardDocumentIcon" class="size-4" />{{ copied ? 'Copied' : 'Copy source' }}
                </button>
            </div>

            <p v-if="skill.parent" class="text-sm text-slate-500 dark:text-slate-400">Forked from <Link :href="`/skills/${skill.parent.id}`" class="underline">{{ skill.parent.name }}</Link>, version {{ skill.parent.version }}.</p>
            <template v-if="view === 'read'">
                <section aria-labelledby="agent-instructions" class="max-w-[70ch]">
                    <h2 id="agent-instructions" class="text-sm font-medium text-slate-800 dark:text-white">Agent instructions</h2>
                    <p class="mt-1 text-sm leading-relaxed text-slate-600 dark:text-slate-400">{{ skill.descriptions?.[language] ?? skill.description }}</p>
                </section>
                <hr class="border-slate-800/10 dark:border-white/15" />
                <article class="skill-prose" v-html="html" />
            </template>
            <pre v-else class="max-w-[90ch] overflow-x-auto whitespace-pre-wrap break-words rounded-lg bg-slate-50 p-4 font-mono text-[0.8125rem] leading-relaxed text-slate-800 ring-1 ring-slate-200 dark:bg-slate-900 dark:text-slate-200 dark:ring-slate-800">{{ source }}</pre>

            <ShareQr :share="share" :unavailable="skill.editable && !skill.is_system ? 'It\'s private, so it has no QR code or public page. Make it unlisted or public in Edit.' : null" />

            <footer class="flex flex-wrap gap-x-3 gap-y-1 border-t border-slate-200 pt-3 text-xs text-slate-500 dark:text-slate-400 dark:border-slate-800">
                <span class="font-mono">{{ skill.handle }} v{{ skill.version }}</span>
                <span v-if="!skill.is_system && skill.owner">by {{ skill.owner.name ?? skill.owner }}</span>
                <a v-if="skill.source_url" :href="skill.source_url" class="text-sky-700 hover:underline dark:text-sky-400" rel="noopener" target="_blank">Source on GitHub</a>
            </footer>
        </div>
    </AppLayout>
</template>
