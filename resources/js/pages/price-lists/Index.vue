<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { BadgePercent, ChevronRight, Plus } from '@lucide/vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { index, show, store } from '@/routes/price-lists';

type List = {
    id: string;
    name: string;
    discount_pct: string;
    is_active: boolean;
    customers: number;
    items: number;
};

defineProps<{ lists: List[] }>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Price lists', href: index() }] },
});

const { t } = useTrans();
const form = useForm({ name: '', discount_pct: '' });
const pct = (v: string) => String(Number(v));

function add(): void {
    form.post(store().url, { preserveScroll: true });
}
</script>

<template>
    <Head :title="t('Price lists')" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-5 p-4 md:p-6">
        <header>
            <h1 class="text-2xl font-extrabold tracking-tight">
                {{ t('Price lists') }}
            </h1>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Special rates for some customers, like wholesale buyers or dealers. Put a customer on a list and their bills use its rates by themselves.',
                    )
                }}
            </p>
        </header>

        <form
            class="grid gap-3 rounded-xl border bg-card p-4 shadow-xs sm:grid-cols-[1fr_12rem_auto] sm:items-end"
            @submit.prevent="add"
        >
            <div class="grid gap-1.5">
                <Label for="list-name">{{ t('Name') }}</Label>
                <Input
                    id="list-name"
                    v-model="form.name"
                    :placeholder="t('e.g. Wholesale')"
                    maxlength="60"
                    data-test="price-list-name"
                />
                <InputError :message="form.errors.name" />
            </div>
            <div class="grid gap-1.5">
                <Label for="list-pct">{{ t('% below selling price') }}</Label>
                <Input
                    id="list-pct"
                    v-model="form.discount_pct"
                    type="number"
                    inputmode="decimal"
                    min="0"
                    max="90"
                    step="0.01"
                    placeholder="0"
                    data-test="price-list-pct"
                />
                <InputError :message="form.errors.discount_pct" />
            </div>
            <Button
                type="submit"
                :disabled="form.processing || !form.name.trim()"
                data-test="add-price-list"
                ><Plus class="size-4" />{{ t('Add price list') }}</Button
            >
        </form>

        <p
            v-if="!lists.length"
            class="rounded-xl border border-dashed p-6 text-center text-sm text-muted-foreground"
        >
            {{
                t(
                    'No price lists yet. Add one above, for example "Wholesale" at 5% below the selling price.',
                )
            }}
        </p>

        <ul v-else class="grid gap-2">
            <li v-for="list in lists" :key="list.id">
                <Link
                    :href="show(list.id)"
                    class="flex items-center gap-3 rounded-xl border bg-card p-4 shadow-xs transition hover:border-primary focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    :class="list.is_active ? '' : 'opacity-60'"
                    :data-test="`price-list-${list.name}`"
                >
                    <span
                        class="flex size-10 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary"
                        aria-hidden="true"
                        ><BadgePercent class="size-5"
                    /></span>
                    <span class="grid min-w-0 flex-1 gap-0.5">
                        <span class="font-semibold"
                            >{{ list.name }}
                            <span
                                v-if="!list.is_active"
                                class="text-xs font-normal text-muted-foreground"
                                >· {{ t('Switched off') }}</span
                            ></span
                        >
                        <span class="text-xs text-muted-foreground">
                            {{
                                Number(list.discount_pct) > 0
                                    ? t(':pct% below selling price', {
                                          pct: pct(list.discount_pct),
                                      })
                                    : t('Selling price')
                            }}
                            ·
                            {{
                                t(':count fixed rates', {
                                    count: list.items,
                                })
                            }}
                            ·
                            {{
                                t(':count customers', {
                                    count: list.customers,
                                })
                            }}
                        </span>
                    </span>
                    <ChevronRight class="size-4 text-muted-foreground" />
                </Link>
            </li>
        </ul>
    </div>
</template>
