<script setup lang="ts">
import { Head, Link, usePoll } from '@inertiajs/vue3';
import { ImageOff, Sparkles } from '@lucide/vue';
import { watch } from 'vue';
import {
    create,
    index,
} from '@/actions/App/Http/Controllers/GenerationController';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { formatUsd } from '@/lib/money';

type Status = 'pending' | 'queued' | 'processing' | 'succeeded' | 'failed';

type GenerationRow = {
    id: string;
    prompt: string;
    size: string;
    width: number;
    height: number;
    quality: string;
    status: Status;
    estimatedMinNanos: number;
    estimatedMaxNanos: number;
    priceNanos: number | null;
    imageUrl: string | null;
    imageExpired: boolean;
    error: string | null;
    createdAt: string;
};

type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

const props = defineProps<{
    generations: Paginated<GenerationRow>;
    hasActive: boolean;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'History', href: index() }],
    },
});

// Reload only these two props every 2s, and only while something is running.
const { start, stop } = usePoll(
    2000,
    { only: ['generations', 'hasActive'] },
    { autoStart: false },
);
watch(
    () => props.hasActive,
    (active) => (active ? start() : stop()),
    { immediate: true },
);

const statusLabel: Record<Status, string> = {
    pending: 'Submitting',
    queued: 'Queued',
    processing: 'Processing',
    succeeded: 'Succeeded',
    failed: 'Failed',
};

function statusVariant(status: Status) {
    if (status === 'succeeded') return 'default';
    if (status === 'failed') return 'destructive';
    return 'secondary';
}

const isActive = (status: Status) =>
    status !== 'succeeded' && status !== 'failed';
</script>

<template>
    <Head title="History" />

    <div class="flex flex-col gap-6 p-4">
        <div class="flex items-center justify-between">
            <div>
                <h1 class="text-xl font-semibold">History</h1>
                <p class="text-sm text-muted-foreground">
                    Every generation, its estimate, and what you were actually
                    charged.
                </p>
            </div>
            <Button as-child>
                <Link :href="create()"><Sparkles /> New generation</Link>
            </Button>
        </div>

        <div
            v-if="generations.data.length === 0"
            class="rounded-xl border border-dashed p-12 text-center text-muted-foreground"
        >
            No generations yet.
        </div>

        <div v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <Card
                v-for="generation in generations.data"
                :key="generation.id"
                class="overflow-hidden pt-0"
            >
                <div
                    class="flex items-center justify-center bg-muted"
                    :style="{
                        aspectRatio: `${generation.width} / ${generation.height}`,
                    }"
                >
                    <img
                        v-if="generation.imageUrl"
                        :src="generation.imageUrl"
                        :alt="generation.prompt"
                        class="size-full object-cover"
                        loading="lazy"
                    />
                    <div
                        v-else-if="isActive(generation.status)"
                        class="flex flex-col items-center gap-2 text-sm text-muted-foreground"
                    >
                        <Spinner /> {{ statusLabel[generation.status] }}…
                    </div>
                    <div
                        v-else-if="generation.imageExpired"
                        class="flex flex-col items-center gap-2 text-sm text-muted-foreground"
                    >
                        <ImageOff /> Image link expired
                    </div>
                    <p
                        v-else-if="generation.error"
                        class="p-6 text-center text-sm text-destructive"
                    >
                        {{ generation.error }}
                    </p>
                </div>

                <CardContent class="flex flex-col gap-3">
                    <p class="line-clamp-2 text-sm">{{ generation.prompt }}</p>

                    <div class="flex flex-wrap gap-2">
                        <Badge :variant="statusVariant(generation.status)">
                            {{ statusLabel[generation.status] }}
                        </Badge>
                        <Badge variant="outline">{{ generation.size }}</Badge>
                        <Badge variant="outline">{{
                            generation.quality
                        }}</Badge>
                    </div>

                    <dl class="grid grid-cols-2 gap-1 text-sm">
                        <dt class="text-muted-foreground">Estimate</dt>
                        <dd class="text-right tabular-nums">
                            {{ formatUsd(generation.estimatedMinNanos) }} –
                            {{ formatUsd(generation.estimatedMaxNanos) }}
                        </dd>
                        <dt class="text-muted-foreground">Charged</dt>
                        <dd class="text-right font-medium tabular-nums">
                            <template v-if="generation.priceNanos !== null">
                                {{ formatUsd(generation.priceNanos) }}
                            </template>
                            <template
                                v-else-if="generation.status === 'failed'"
                            >
                                Not charged
                            </template>
                            <template v-else>—</template>
                        </dd>
                    </dl>
                </CardContent>
            </Card>
        </div>

        <div
            v-if="generations.last_page > 1"
            class="flex items-center justify-between text-sm"
        >
            <Button
                variant="outline"
                :disabled="!generations.prev_page_url"
                as-child
            >
                <Link :href="generations.prev_page_url ?? ''" preserve-scroll
                    >Previous</Link
                >
            </Button>
            <span class="text-muted-foreground">
                Page {{ generations.current_page }} of
                {{ generations.last_page }}
            </span>
            <Button
                variant="outline"
                :disabled="!generations.next_page_url"
                as-child
            >
                <Link :href="generations.next_page_url ?? ''" preserve-scroll
                    >Next</Link
                >
            </Button>
        </div>
    </div>
</template>
