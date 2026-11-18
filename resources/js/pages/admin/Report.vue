<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { CheckCircle2, XCircle } from '@lucide/vue';
import { ref } from 'vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

type UserRow = {
    name: string;
    email: string;
    generations: number;
    charged: string;
    cost: string;
    profit: string;
};
type Day = {
    date: string;
    generations: number;
    charged: string;
    cost: string;
    profit: string;
    reported_cost: string | null;
    reported_generations: number | null;
    matches: boolean | null;
    users: UserRow[];
};

const props = defineProps<{
    start: string;
    end: string;
    days: Day[];
    totals: {
        generations: number;
        charged: string;
        cost: string;
        reported_cost: string | null;
        profit: string;
        matches: boolean | null;
    };
    usage_error: string | null;
}>();

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Operators report', href: '/admin/report' }],
    },
});

const start = ref(props.start);
const end = ref(props.end);
const apply = () =>
    router.get(
        '/admin/report',
        { start: start.value, end: end.value },
        { preserveState: true },
    );
</script>

<template>
    <Head title="Operators report" />

    <div class="space-y-6 p-4">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-xl font-semibold">Operators report</h1>
                <p class="text-sm text-muted-foreground">
                    Per UTC day, by completion date (Pixelforge bills a
                    generation on the day it completed). Provider cost is
                    checked against Pixelforge's GET /v1/usage for this app's
                    API key.
                </p>
            </div>
            <form class="flex items-end gap-2" @submit.prevent="apply">
                <div class="grid gap-1">
                    <Label for="start">From</Label
                    ><Input id="start" v-model="start" type="date" />
                </div>
                <div class="grid gap-1">
                    <Label for="end">To</Label
                    ><Input id="end" v-model="end" type="date" />
                </div>
                <Button type="submit">Show</Button>
            </form>
        </div>

        <p
            v-if="usage_error"
            class="rounded-md border border-red-300 p-3 text-sm text-red-600"
        >
            {{ usage_error }}
        </p>

        <div class="grid gap-4 sm:grid-cols-4">
            <div class="rounded-xl border p-4">
                <div class="text-sm text-muted-foreground">Users charged</div>
                <div class="text-2xl font-semibold">{{ totals.charged }}</div>
            </div>
            <div class="rounded-xl border p-4">
                <div class="text-sm text-muted-foreground">
                    Provider cost (ours)
                </div>
                <div class="text-2xl font-semibold">${{ totals.cost }}</div>
            </div>
            <div class="rounded-xl border p-4">
                <div class="text-sm text-muted-foreground">
                    Provider cost (Pixelforge)
                </div>
                <div class="flex items-center gap-2 text-2xl font-semibold">
                    {{
                        totals.reported_cost !== null
                            ? '$' + totals.reported_cost
                            : 'n/a'
                    }}
                    <CheckCircle2
                        v-if="totals.matches === true"
                        class="size-5 text-emerald-600"
                    />
                    <XCircle
                        v-else-if="totals.matches === false"
                        class="size-5 text-red-600"
                    />
                </div>
            </div>
            <div class="rounded-xl border p-4">
                <div class="text-sm text-muted-foreground">Profit</div>
                <div class="text-2xl font-semibold">{{ totals.profit }}</div>
            </div>
        </div>

        <div class="overflow-x-auto rounded-xl border">
            <table class="w-full text-sm">
                <thead class="bg-muted/50 text-left">
                    <tr>
                        <th class="p-3">Day (UTC)</th>
                        <th class="p-3">User</th>
                        <th class="p-3 text-right">Images</th>
                        <th class="p-3 text-right">Charged</th>
                        <th class="p-3 text-right">Provider cost</th>
                        <th class="p-3 text-right">Pixelforge says</th>
                        <th class="p-3 text-right">Profit</th>
                    </tr>
                </thead>
                <tbody>
                    <template v-for="day in days" :key="day.date">
                        <tr
                            class="border-t font-medium"
                            :class="{
                                'text-muted-foreground':
                                    !day.generations &&
                                    !day.reported_generations,
                            }"
                        >
                            <td class="p-3">{{ day.date }}</td>
                            <td class="p-3">All users</td>
                            <td class="p-3 text-right">
                                {{ day.generations }}
                            </td>
                            <td class="p-3 text-right">{{ day.charged }}</td>
                            <td class="p-3 text-right font-mono">
                                ${{ day.cost }}
                            </td>
                            <td class="p-3 text-right font-mono">
                                <span class="inline-flex items-center gap-1">
                                    {{
                                        day.reported_cost !== null
                                            ? '$' + day.reported_cost
                                            : 'n/a'
                                    }}
                                    <CheckCircle2
                                        v-if="day.matches === true"
                                        class="size-4 text-emerald-600"
                                    />
                                    <XCircle
                                        v-else-if="day.matches === false"
                                        class="size-4 text-red-600"
                                    />
                                </span>
                            </td>
                            <td class="p-3 text-right">{{ day.profit }}</td>
                        </tr>
                        <tr
                            v-for="u in day.users"
                            :key="day.date + u.email"
                            class="text-muted-foreground"
                        >
                            <td></td>
                            <td class="p-2 pl-3">
                                {{ u.name }}
                                <span class="text-xs">({{ u.email }})</span>
                            </td>
                            <td class="p-2 text-right">{{ u.generations }}</td>
                            <td class="p-2 text-right">{{ u.charged }}</td>
                            <td class="p-2 text-right font-mono">
                                ${{ u.cost }}
                            </td>
                            <td></td>
                            <td class="p-2 text-right">{{ u.profit }}</td>
                        </tr>
                    </template>
                </tbody>
            </table>
        </div>
    </div>
</template>
