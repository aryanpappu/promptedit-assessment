<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { ImageOff, Loader2 } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import ReferenceUrls from '@/components/ReferenceUrls.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { estimate, formatNano, type Pricing } from '@/lib/money';

type Generation = {
    id: number;
    status:
        | 'pending'
        | 'queued'
        | 'processing'
        | 'succeeded'
        | 'failed'
        | 'rejected';
    prompt: string;
    size: string;
    quality: string;
    reference_images: string[];
    estimated_price: string;
    max_price: string;
    price: string | null;
    usage: Record<string, number> | null;
    image_url: string | null;
    image_expired: boolean;
    error: string | null;
    created_at: string;
    completed_at: string | null;
};

const props = defineProps<{
    generations: Generation[];
    balance: string;
    balance_nano: string;
    pricing: Pricing;
    markup_percent: number;
    options: { sizes: string[]; qualities: string[] };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Generate', href: '/generations' }] },
});

const draft = useForm({
    prompt: '',
    size: '1024x1024',
    quality: 'medium',
    reference_images: [] as string[],
});

const quote = computed(() =>
    estimate(
        props.pricing,
        props.markup_percent,
        draft.prompt,
        draft.size,
        draft.quality,
        draft.reference_images.filter(Boolean).length,
    ),
);
const promptChars = computed(() => Array.from(draft.prompt).length);
const canAfford = computed(() => BigInt(props.balance_nano) >= quote.value.max);

const submitDisabled = computed(
    () => draft.processing || !draft.prompt.trim() || !canAfford.value,
);
const referenceError = computed(() => {
    const errors = draft.errors as Record<string, string | undefined>;
    return (
        errors.reference_images ??
        Object.entries(errors).find(([k]) =>
            k.startsWith('reference_images.'),
        )?.[1]
    );
});

function submit() {
    draft.post('/generations', {
        preserveScroll: true,
        onSuccess: () => draft.reset('prompt', 'reference_images'),
    });
}

function buyCredits() {
    router.post('/credits', {}, { preserveScroll: true });
}

// Live status: refresh only the history and balance while anything is still running.
const running = computed(() =>
    props.generations.some((g) =>
        ['pending', 'queued', 'processing'].includes(g.status),
    ),
);
let timer: ReturnType<typeof setInterval> | undefined;
function startPolling() {
    stopPolling();
    timer = setInterval(
        () =>
            router.reload({ only: ['generations', 'balance', 'balance_nano'] }),
        2500,
    );
}
function stopPolling() {
    if (timer) clearInterval(timer);
    timer = undefined;
}
watch(running, (now) => (now ? startPolling() : stopPolling()));
onMounted(() => running.value && startPolling());
onBeforeUnmount(stopPolling);

const statusStyle: Record<Generation['status'], string> = {
    pending: 'bg-muted text-muted-foreground',
    queued: 'bg-amber-100 text-amber-900 dark:bg-amber-900/40 dark:text-amber-200',
    processing:
        'bg-blue-100 text-blue-900 dark:bg-blue-900/40 dark:text-blue-200',
    succeeded:
        'bg-emerald-100 text-emerald-900 dark:bg-emerald-900/40 dark:text-emerald-200',
    failed: 'bg-red-100 text-red-900 dark:bg-red-900/40 dark:text-red-200',
    rejected: 'bg-red-100 text-red-900 dark:bg-red-900/40 dark:text-red-200',
};
const statusLabel: Record<Generation['status'], string> = {
    pending: 'Sending',
    queued: 'Queued',
    processing: 'Processing',
    succeeded: 'Done',
    failed: 'Failed',
    rejected: 'Not accepted',
};
const badgeClass = (status: Generation['status']) => statusStyle[status];
const badgeLabel = (status: Generation['status']) => statusLabel[status];
const tokenLabels: Record<string, string> = {
    input_text_tokens: 'Prompt text',
    input_image_tokens: 'Reference images',
    output_tokens: 'Image output',
    reasoning_tokens: 'Model reasoning',
};
const time = (iso: string) => new Date(iso).toLocaleString();
</script>

<template>
    <Head title="Generate" />

    <div class="flex flex-1 flex-col gap-6 p-4 lg:flex-row lg:items-start">
        <Card class="w-full lg:sticky lg:top-4 lg:max-w-md">
            <CardHeader>
                <CardTitle>New image</CardTitle>
                <CardDescription>
                    Balance
                    <span class="font-semibold text-foreground">{{
                        balance
                    }}</span>
                    <Button
                        variant="link"
                        size="sm"
                        class="h-auto px-1"
                        @click="buyCredits"
                        >Buy $5.00 credits</Button
                    >
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form class="space-y-5" @submit.prevent="submit">
                    <div class="grid gap-2">
                        <Label for="prompt">Prompt</Label>
                        <textarea
                            id="prompt"
                            v-model="draft.prompt"
                            rows="4"
                            maxlength="4000"
                            required
                            placeholder="A lighthouse on a cliff at dawn, oil painting"
                            class="min-h-24 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                        ></textarea>
                        <div
                            class="flex justify-between text-xs text-muted-foreground"
                        >
                            <span
                                >Test keywords: [fail] [slow] [duplicate]
                                [blocked] [overloaded]</span
                            >
                            <span>{{ promptChars }}/4000</span>
                        </div>
                        <InputError :message="draft.errors.prompt" />
                    </div>

                    <div class="grid grid-cols-2 gap-4">
                        <div class="grid gap-2">
                            <Label for="size">Size</Label>
                            <select
                                id="size"
                                v-model="draft.size"
                                class="h-9 rounded-md border border-input bg-transparent px-3 text-sm"
                            >
                                <option
                                    v-for="s in options.sizes"
                                    :key="s"
                                    :value="s"
                                >
                                    {{ s }}
                                </option>
                            </select>
                        </div>
                        <div class="grid gap-2">
                            <Label for="quality">Quality</Label>
                            <select
                                id="quality"
                                v-model="draft.quality"
                                class="h-9 rounded-md border border-input bg-transparent px-3 text-sm capitalize"
                            >
                                <option
                                    v-for="q in options.qualities"
                                    :key="q"
                                    :value="q"
                                >
                                    {{ q }}
                                </option>
                            </select>
                        </div>
                    </div>

                    <ReferenceUrls v-model="draft.reference_images">
                        <InputError :message="referenceError" />
                    </ReferenceUrls>

                    <div class="rounded-lg border bg-muted/40 p-3 text-sm">
                        <div class="flex items-baseline justify-between">
                            <span class="text-muted-foreground"
                                >Estimated cost</span
                            >
                            <span class="text-lg font-semibold">{{
                                formatNano(quote.estimate)
                            }}</span>
                        </div>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Between {{ formatNano(quote.min) }} and
                            {{ formatNano(quote.max) }}. Prompt length and the
                            model's reasoning are only known once the image is
                            made, so you pay the exact cost then. We reserve
                            {{ formatNano(quote.max) }} until it finishes, and
                            failed images are free.
                        </p>
                    </div>

                    <Button
                        type="submit"
                        class="w-full"
                        :disabled="submitDisabled"
                    >
                        <Loader2
                            v-if="draft.processing"
                            class="size-4 animate-spin"
                        />
                        {{ canAfford ? 'Generate' : 'Not enough credits' }}
                    </Button>
                </form>
            </CardContent>
        </Card>

        <section class="min-w-0 flex-1 space-y-3">
            <h2 class="text-lg font-semibold">History</h2>
            <p
                v-if="!generations.length"
                class="rounded-lg border border-dashed p-8 text-center text-sm text-muted-foreground"
            >
                No images yet. Your generations and what each one cost will
                appear here.
            </p>

            <article
                v-for="g in generations"
                :key="g.id"
                class="flex gap-4 rounded-xl border p-3"
            >
                <div
                    class="flex size-28 shrink-0 items-center justify-center overflow-hidden rounded-lg bg-muted"
                >
                    <a
                        v-if="g.image_url && !g.image_expired"
                        :href="g.image_url"
                        target="_blank"
                        rel="noopener"
                    >
                        <img
                            :src="g.image_url"
                            :alt="g.prompt"
                            class="size-28 object-cover"
                        />
                    </a>
                    <Loader2
                        v-else-if="
                            ['pending', 'queued', 'processing'].includes(
                                g.status,
                            )
                        "
                        class="size-6 animate-spin text-muted-foreground"
                    />
                    <ImageOff v-else class="size-6 text-muted-foreground" />
                </div>

                <div class="min-w-0 flex-1 space-y-1.5">
                    <div class="flex flex-wrap items-center gap-2">
                        <Badge :class="badgeClass(g.status)" class="border-0">{{
                            badgeLabel(g.status)
                        }}</Badge>
                        <span class="text-xs text-muted-foreground"
                            >{{ g.size }} · {{ g.quality }} ·
                            {{ time(g.created_at) }}</span
                        >
                    </div>
                    <p class="line-clamp-2 text-sm">{{ g.prompt }}</p>

                    <div class="flex flex-wrap gap-x-4 text-sm">
                        <span v-if="g.price"
                            >Cost <strong>{{ g.price }}</strong></span
                        >
                        <span
                            v-else-if="
                                ['failed', 'rejected'].includes(g.status)
                            "
                            >Cost <strong>$0.00</strong> (not charged)</span
                        >
                        <span class="text-muted-foreground"
                            >Estimated {{ g.estimated_price }}</span
                        >
                        <span
                            v-if="
                                !g.price &&
                                !['failed', 'rejected'].includes(g.status)
                            "
                            class="text-muted-foreground"
                        >
                            Reserved {{ g.max_price }}
                        </span>
                    </div>

                    <p
                        v-if="g.error"
                        class="text-sm text-red-600 dark:text-red-400"
                    >
                        {{ g.error }}
                    </p>
                    <p
                        v-if="g.image_expired"
                        class="text-xs text-muted-foreground"
                    >
                        Image link expired after 24 hours.
                    </p>

                    <details
                        v-if="g.usage"
                        class="text-xs text-muted-foreground"
                    >
                        <summary class="cursor-pointer">Token usage</summary>
                        <ul class="mt-1 grid grid-cols-2 gap-x-4">
                            <li v-for="(label, key) in tokenLabels" :key="key">
                                {{ label }}:
                                {{ g.usage[key]?.toLocaleString() }}
                            </li>
                        </ul>
                    </details>
                </div>
            </article>
        </section>
    </div>
</template>
