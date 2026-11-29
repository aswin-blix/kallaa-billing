<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { Plus, Search } from '@lucide/vue';
import { ref, watch } from 'vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useTrans } from '@/composables/useTrans';
import { daysUntil, licenceBadge } from '@/lib/admin';
import { formatDate } from '@/lib/format';
import { create, index, show } from '@/routes/admin/accounts';

type Row = {
    id: string;
    name: string;
    contact_name: string | null;
    contact_phone: string | null;
    status: string;
    stores: number;
    owner: { name: string; email: string | null; phone: string | null } | null;
    next_expiry: string | null;
};

const props = defineProps<{
    accounts: {
        data: Row[];
        last_page: number;
        links: { url: string | null; label: string; active: boolean }[];
    };
    filters: { search: string; status: string | null };
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Accounts', href: index() }] },
});

const { t, locale } = useTrans();
const search = ref(props.filters.search);
const status = ref(props.filters.status ?? '');
let timer: ReturnType<typeof setTimeout> | undefined;
watch([search, status], () => {
    clearTimeout(timer);
    timer = setTimeout(
        () =>
            router.get(
                index(),
                {
                    search: search.value || undefined,
                    status: status.value || undefined,
                },
                { preserveState: true, replace: true },
            ),
        300,
    );
});
</script>

<template>
    <Head :title="t('Accounts')" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Accounts') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t(
                            'Every business using Kallaa, with its stores and owner.',
                        )
                    }}
                </p>
            </div>
            <Button as-child>
                <Link :href="create()"
                    ><Plus class="size-4" />{{ t('New account') }}</Link
                >
            </Button>
        </header>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative min-w-60 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="search"
                    type="search"
                    class="pl-9"
                    :placeholder="t('Name, phone, email or store code')"
                />
            </div>
            <select
                v-model="status"
                class="h-9 rounded-md border border-input bg-card px-3 text-sm"
                :aria-label="t('Status')"
            >
                <option value="">{{ t('Any status') }}</option>
                <option value="active">{{ t('Active') }}</option>
                <option value="suspended">{{ t('Suspended') }}</option>
            </select>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[760px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Account') }}</th>
                        <th class="px-4 py-3">{{ t('Owner') }}</th>
                        <th class="px-4 py-3 text-right">{{ t('Stores') }}</th>
                        <th class="px-4 py-3">
                            {{ t('Next licence expiry') }}
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="a in accounts.data"
                        :key="a.id"
                        class="cursor-pointer hover:bg-muted/40"
                        @click="router.visit(show(a.id))"
                    >
                        <td class="px-4 py-2.5">
                            <Link
                                :href="show(a.id)"
                                class="font-semibold hover:underline"
                                >{{ a.name }}</Link
                            >
                            <span
                                v-if="a.status === 'suspended'"
                                class="ml-2 rounded-full bg-destructive/10 px-2 py-0.5 text-xs text-destructive"
                                >{{ t('Suspended') }}</span
                            >
                            <p class="text-xs text-muted-foreground">
                                {{ a.contact_name
                                }}<template v-if="a.contact_phone">
                                    · {{ a.contact_phone }}</template
                                >
                            </p>
                        </td>
                        <td class="px-4 py-2.5">
                            <template v-if="a.owner">
                                {{ a.owner.name }}
                                <p class="text-xs text-muted-foreground">
                                    {{ a.owner.email }}
                                </p>
                            </template>
                            <span v-else class="text-muted-foreground">—</span>
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ a.stores }}
                        </td>
                        <td class="px-4 py-2.5">
                            <template v-if="a.next_expiry">
                                {{ formatDate(a.next_expiry, locale) }}
                                <span
                                    class="ml-1 rounded-full px-2 py-0.5 text-xs font-semibold"
                                    :class="
                                        licenceBadge(
                                            daysUntil(a.next_expiry),
                                            'active',
                                        ).tone
                                    "
                                    >{{
                                        t(
                                            licenceBadge(
                                                daysUntil(a.next_expiry),
                                                'active',
                                            ).label,
                                            licenceBadge(
                                                daysUntil(a.next_expiry),
                                                'active',
                                            ).values,
                                        )
                                    }}</span
                                >
                            </template>
                            <span v-else class="text-muted-foreground">—</span>
                        </td>
                    </tr>
                    <tr v-if="!accounts.data.length">
                        <td
                            colspan="4"
                            class="px-4 py-12 text-center text-muted-foreground"
                        >
                            {{ t('No accounts match.') }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <Pagination :links="accounts.links" :last-page="accounts.last_page" />
    </div>
</template>
