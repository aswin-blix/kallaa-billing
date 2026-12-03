<script setup lang="ts">
import { Head, Link, router, setLayoutProps } from '@inertiajs/vue3';
import { ArrowLeft, Ban, PackageCheck } from '@lucide/vue';
import { ref } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useTrans } from '@/composables/useTrans';
import {
    formatDate,
    formatDateTime,
    formatMoney,
    formatQuantity,
} from '@/lib/format';
import { soldBatchText } from '@/lib/batches';
import type { SoldBatch } from '@/lib/batches';
import { transferStatus } from '@/lib/transfers';
import { movements } from '@/routes/stock';
import { cancel, index, receive, show } from '@/routes/transfers';

type Item = {
    id: string;
    product: { id: string; code: string; name: string } | null;
    batches: SoldBatch[];
    unit: string | null;
    decimals: number;
    qty: string;
    unit_cost: string;
    value: string;
};

const props = defineProps<{
    transfer: {
        id: string;
        number: string;
        status: string;
        direction: 'in' | 'out';
        sent_on: string;
        from: string | null;
        to: string | null;
        item_count: number;
        value: string;
        notes: string | null;
        sent_by: string | null;
        received_by: string | null;
        received_at: string | null;
        cancelled_at: string | null;
        items: Item[];
    };
    can: { receive: boolean; cancel: boolean };
}>();

const { t, locale } = useTrans();
const money = (v: string | number) => formatMoney(v, locale.value);

setLayoutProps({
    breadcrumbs: [
        { title: 'Transfers', href: index() },
        { title: props.transfer.number, href: show(props.transfer.id) },
    ],
});

const confirming = ref<'receive' | 'cancel' | null>(null);
const busy = ref(false);
const error = ref<string | undefined>();

function act(): void {
    if (!confirming.value) return;
    const route = confirming.value === 'receive' ? receive : cancel;
    busy.value = true;
    router.post(
        route(props.transfer.id),
        {},
        {
            preserveScroll: true,
            onSuccess: () => (confirming.value = null),
            onError: (e) => (error.value = e.transfer),
            onFinish: () => (busy.value = false),
        },
    );
}
</script>

<template>
    <Head :title="transfer.number" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <p class="text-sm text-muted-foreground">
                    {{
                        transfer.direction === 'in'
                            ? t('Transfer coming in')
                            : t('Transfer sent out')
                    }}
                </p>
                <h1
                    class="flex items-center gap-3 font-mono text-2xl font-extrabold tracking-tight"
                >
                    {{ transfer.number }}
                    <span
                        class="rounded-full px-2.5 py-0.5 font-sans text-xs font-semibold"
                        :class="transferStatus[transfer.status]?.tone"
                        >{{
                            t(
                                transferStatus[transfer.status]?.label ??
                                    transfer.status,
                            )
                        }}</span
                    >
                </h1>
                <p class="mt-1 text-sm">
                    <b>{{ transfer.from }}</b> → <b>{{ transfer.to }}</b>
                </p>
                <p class="text-sm text-muted-foreground">
                    {{ t('Sent') }} {{ formatDate(transfer.sent_on, locale) }}
                    <template v-if="transfer.sent_by">
                        · {{ transfer.sent_by }}</template
                    >
                    <template v-if="transfer.received_at">
                        <br />{{ t('Received') }}
                        {{ formatDateTime(transfer.received_at, locale) }}
                        <template v-if="transfer.received_by">
                            · {{ transfer.received_by }}</template
                        >
                    </template>
                    <template v-if="transfer.cancelled_at">
                        <br />{{ t('Cancelled') }}
                        {{ formatDateTime(transfer.cancelled_at, locale) }}
                    </template>
                </p>
                <p v-if="transfer.notes" class="mt-1 text-sm">
                    {{ transfer.notes }}
                </p>
            </div>
            <div class="flex flex-col items-end gap-3">
                <div class="text-right">
                    <p
                        class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                    >
                        {{ t('Value at cost') }}
                    </p>
                    <p class="text-2xl font-extrabold tabular-nums">
                        {{ money(transfer.value) }}
                    </p>
                </div>
                <div class="flex gap-2">
                    <Button
                        v-if="can.receive"
                        data-test="receive-transfer"
                        @click="
                            error = undefined;
                            confirming = 'receive';
                        "
                        ><PackageCheck class="size-4" />{{
                            t('Receive stock')
                        }}</Button
                    >
                    <Button
                        v-if="can.cancel"
                        variant="outline"
                        data-test="cancel-transfer"
                        @click="
                            error = undefined;
                            confirming = 'cancel';
                        "
                        ><Ban class="size-4" />{{
                            t('Cancel transfer')
                        }}</Button
                    >
                </div>
            </div>
        </header>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[560px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th class="px-4 py-3">{{ t('Product') }}</th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Quantity') }}
                        </th>
                        <th class="px-4 py-3 text-right">
                            {{ t('Cost / unit') }}
                        </th>
                        <th class="px-4 py-3 text-right">{{ t('Value') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr v-for="i in transfer.items" :key="i.id">
                        <td class="px-4 py-2.5">
                            <Link
                                v-if="i.product"
                                :href="
                                    movements({
                                        query: { product: i.product.id },
                                    })
                                "
                                class="font-semibold hover:underline"
                                >{{ i.product.name }}</Link
                            >
                            <p class="text-xs text-muted-foreground">
                                {{ i.product?.code }}
                            </p>
                            <p
                                v-if="i.batches.length"
                                class="text-xs text-muted-foreground"
                            >
                                {{ soldBatchText(i.batches, t) }}
                            </p>
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ formatQuantity(i.qty, i.decimals) }}
                            {{ i.unit }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(i.unit_cost) }}
                        </td>
                        <td class="px-4 py-2.5 text-right tabular-nums">
                            {{ money(i.value) }}
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div>
            <Button variant="outline" as-child>
                <Link :href="index()"
                    ><ArrowLeft class="size-4" />{{ t('Back') }}</Link
                >
            </Button>
        </div>
    </div>

    <Dialog
        :open="confirming !== null"
        @update:open="(v) => !v && (confirming = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    confirming === 'receive'
                        ? t('Receive this stock?')
                        : t('Cancel this transfer?')
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        confirming === 'receive'
                            ? t(
                                  'Every item is added to this store’s stock at the cost it was sent with. If something is short, fix it with a stock count afterwards.',
                              )
                            : t(
                                  'The stock comes back into this store and the other store can no longer receive it.',
                              )
                    }}
                </DialogDescription>
            </DialogHeader>
            <InputError :message="error" />
            <DialogFooter>
                <Button variant="outline" @click="confirming = null">{{
                    t('Back')
                }}</Button>
                <Button
                    :variant="
                        confirming === 'cancel' ? 'destructive' : 'default'
                    "
                    :disabled="busy"
                    data-test="confirm-transfer-action"
                    @click="act"
                    >{{
                        confirming === 'receive'
                            ? t('Receive stock')
                            : t('Cancel transfer')
                    }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
