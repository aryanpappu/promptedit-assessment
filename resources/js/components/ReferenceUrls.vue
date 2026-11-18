<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const MAX = 4;
// Bound from script: a literal "https://" attribute trips vue-tsc's v-for scope in this version.
const PLACEHOLDER = 'https://example.com/style.png';
const urls = defineModel<string[]>({ required: true });

function add() {
    if (urls.value.length < MAX) urls.value = [...urls.value, ''];
}
function remove(position: number) {
    urls.value = urls.value.filter((_, i) => i !== position);
}
function setAt(position: number, value: string | number) {
    urls.value = urls.value.map((u, i) => (i === position ? String(value) : u));
}
</script>

<template>
    <div class="grid gap-2">
        <div class="flex items-center justify-between">
            <Label>
                Reference images
                <span class="font-normal text-muted-foreground"
                    >(optional, up to 4)</span
                >
            </Label>
            <Button
                type="button"
                variant="ghost"
                size="sm"
                :disabled="urls.length >= MAX"
                @click="add"
            >
                <Plus class="size-4" /> Add URL
            </Button>
        </div>
        <div v-for="(url, position) in urls" :key="position" class="flex gap-2">
            <Input
                :model-value="url"
                type="url"
                :placeholder="PLACEHOLDER"
                @update:model-value="(v: string | number) => setAt(position, v)"
            />
            <Button
                type="button"
                variant="ghost"
                size="icon"
                aria-label="Remove"
                @click="remove(position)"
            >
                <Trash2 class="size-4" />
            </Button>
        </div>
        <slot />
    </div>
</template>
