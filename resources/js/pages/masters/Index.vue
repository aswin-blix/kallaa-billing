<script setup lang="ts">
import { Head, router, setLayoutProps, useForm } from '@inertiajs/vue3';
import { Check, Pencil, Plus, Search, Trash2 } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { useTrans } from '@/composables/useTrans';
import { formatMoney } from '@/lib/format';
import {
    destroy as destroyRecord,
    index as listRecords,
    store as createRecord,
    update as updateRecord,
} from '@/routes/masters';
import { enableSystem } from '@/routes/masters/units';

type Field = {
    key: string;
    label: string;
    type: 'text' | 'textarea' | 'number' | 'money' | 'checkbox' | 'select';
    required?: boolean;
    default?: string | number | boolean;
    options?: [string, string][];
    placeholder?: string;
    hint?: string;
    wide?: boolean;
    lang?: string;
    inputmode?: 'text' | 'tel' | 'email' | 'numeric' | 'decimal';
    upper?: boolean;
};
type Column = {
    key: string;
    label: string;
    type?: 'name' | 'boolean' | 'money' | 'label';
};
type Row = Record<string, unknown> & { id: string; is_active?: boolean };
type Paginated = {
    data: Row[];
    current_page: number;
    last_page: number;
    total: number;
    links: { url: string | null; label: string; active: boolean }[];
};
type SystemUnit = {
    id: number;
    name: string;
    name_ta: string | null;
    short_name: string;
    code: string;
};

const props = defineProps<{
    resource: string;
    definition: {
        title: string;
        singular: string;
        description: string;
        codeKind: string | null;
        columns: Column[];
        fields: Field[];
    };
    rows: Paginated;
    filters: { search: string; status: 'active' | 'inactive' | 'all' };
    nextCode: string | null;
    systemUnits: SystemUnit[];
}>();

watch(
    () => props.resource,
    () =>
        setLayoutProps({
            breadcrumbs: [
                {
                    title: props.definition.title,
                    href: listRecords(props.resource),
                },
            ],
        }),
    { immediate: true },
);

const { t, locale } = useTrans();

const search = ref(props.filters.search);
const status = ref(props.filters.status);
let timer: ReturnType<typeof setTimeout> | undefined;

watch(search, () => {
    clearTimeout(timer);
    timer = setTimeout(reload, 300);
});
watch(status, reload);

function reload(): void {
    router.get(
        listRecords(props.resource),
        { search: search.value || undefined, status: status.value },
        { preserveState: true, preserveScroll: true, replace: true },
    );
}

// ---- add / edit dialog ----
const open = ref(false);
const editing = ref<Row | null>(null);
const confirmDelete = ref<Row | null>(null);

function blank(): FormValues {
    return Object.fromEntries(
        props.definition.fields.map((f) => [
            f.key,
            f.default ?? (f.type === 'checkbox' ? false : ''),
        ]),
    ) as FormValues;
}

type FormValues = Record<string, string | number | boolean | null>;
const form = useForm<FormValues>(blank());

function openAdd(): void {
    editing.value = null;
    form.defaults(blank());
    form.reset();
    form.clearErrors();
    open.value = true;
}

function openEdit(row: Row): void {
    editing.value = row;
    const values: FormValues = Object.fromEntries(
        props.definition.fields.map((f) => {
            const v = row[f.key];
            return [
                f.key,
                f.type === 'checkbox'
                    ? Boolean(v)
                    : v === null || v === undefined
                      ? ''
                      : String(v),
            ];
        }),
    );
    form.defaults(values);
    form.reset();
    form.clearErrors();
    open.value = true;
}

function submit(): void {
    const options = {
        preserveScroll: true,
        onSuccess: () => (open.value = false),
    };
    form.transform((data) =>
        Object.fromEntries(
            Object.entries(data).map(([k, v]) => [
                k,
                v === ''
                    ? null
                    : typeof v === 'string' &&
                        props.definition.fields.find((f) => f.key === k)?.upper
                      ? v.toUpperCase()
                      : v,
            ]),
        ),
    );

    if (editing.value) {
        form.put(updateRecord([props.resource, editing.value.id]).url, options);
    } else {
        form.post(createRecord(props.resource).url, options);
    }
}

function remove(row: Row): void {
    router.delete(destroyRecord([props.resource, row.id]), {
        preserveScroll: true,
        onFinish: () => (confirmDelete.value = null),
    });
}

function enableUnit(unit: SystemUnit): void {
    router.post(enableSystem(unit.id), {}, { preserveScroll: true });
}

const nameColumn = computed(
    () =>
        props.definition.columns.find((c) => c.type === 'name')?.key ?? 'name',
);

function cell(row: Row, column: Column): string {
    const value = row[column.key];
    if (value === null || value === undefined || value === '') return '—';
    if (column.type === 'money')
        return formatMoney(value as string, locale.value);
    if (column.type === 'label')
        return t(String(value).replace(/^./, (c) => c.toUpperCase()));

    return String(value);
}
</script>

<template>
    <Head :title="t(definition.title)" />

    <div class="mx-auto flex w-full max-w-6xl flex-col gap-5 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t(definition.title) }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{ t(definition.description) }}
                </p>
            </div>
            <Button data-test="add-record" @click="openAdd"
                ><Plus class="size-4" />{{
                    t('Add :thing', {
                        thing: t(definition.singular).toLowerCase(),
                    })
                }}</Button
            >
        </header>

        <section
            v-if="resource === 'units' && systemUnits.length"
            class="rounded-xl border bg-card p-4 shadow-xs"
        >
            <h2 class="font-bold">{{ t('Ready-made units') }}</h2>
            <p class="mb-3 text-sm text-muted-foreground">
                {{ t('Click a unit to make it available for your products.') }}
            </p>
            <div class="flex flex-wrap gap-2">
                <button
                    v-for="unit in systemUnits"
                    :key="unit.id"
                    type="button"
                    class="flex items-center gap-1.5 rounded-full border px-3 py-1.5 text-sm transition hover:border-primary hover:bg-primary/5 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                    @click="enableUnit(unit)"
                >
                    <Plus class="size-3.5 text-primary" />
                    {{
                        locale === 'ta' && unit.name_ta
                            ? unit.name_ta
                            : unit.name
                    }}
                    <span class="text-muted-foreground"
                        >({{ unit.short_name }})</span
                    >
                </button>
            </div>
        </section>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative min-w-56 flex-1">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    id="master-search"
                    v-model="search"
                    type="search"
                    class="pl-9"
                    :placeholder="t('Search')"
                />
            </div>
            <div
                class="flex rounded-lg border bg-card p-0.5 text-sm"
                role="group"
            >
                <button
                    v-for="option in ['active', 'inactive', 'all'] as const"
                    :key="option"
                    type="button"
                    class="rounded-md px-3 py-1.5 font-semibold"
                    :class="
                        status === option
                            ? 'bg-primary text-primary-foreground'
                            : 'text-muted-foreground'
                    "
                    :aria-pressed="status === option"
                    @click="status = option"
                >
                    {{
                        t(
                            option === 'active'
                                ? 'Active'
                                : option === 'inactive'
                                  ? 'Switched off'
                                  : 'All',
                        )
                    }}
                </button>
            </div>
        </div>

        <div class="overflow-x-auto rounded-xl border bg-card shadow-xs">
            <table class="w-full min-w-[560px] text-sm">
                <thead
                    class="bg-muted/60 text-left text-xs tracking-wide text-muted-foreground uppercase"
                >
                    <tr>
                        <th
                            v-for="column in definition.columns"
                            :key="column.key"
                            class="px-4 py-3 font-semibold"
                            :class="column.type === 'money' ? 'text-right' : ''"
                        >
                            {{ t(column.label) }}
                        </th>
                        <th class="px-4 py-3">
                            <span class="sr-only">{{ t('Actions') }}</span>
                        </th>
                    </tr>
                </thead>
                <tbody class="divide-y">
                    <tr
                        v-for="row in rows.data"
                        :key="row.id"
                        class="hover:bg-muted/30"
                    >
                        <td
                            v-for="column in definition.columns"
                            :key="column.key"
                            class="px-4 py-3"
                            :class="
                                column.type === 'money'
                                    ? 'text-right tabular-nums'
                                    : ''
                            "
                        >
                            <template v-if="column.type === 'boolean'">
                                <span
                                    v-if="row[column.key]"
                                    class="inline-flex items-center gap-1 text-primary"
                                    ><Check class="size-4" />{{
                                        t('Yes')
                                    }}</span
                                >
                                <span v-else class="text-muted-foreground">{{
                                    t('No')
                                }}</span>
                            </template>
                            <template v-else-if="column.key === nameColumn">
                                <button
                                    type="button"
                                    class="text-left font-semibold hover:underline"
                                    @click="openEdit(row)"
                                >
                                    {{ row[column.key] }}
                                </button>
                                <span
                                    v-if="row.name_ta"
                                    class="block text-xs text-muted-foreground"
                                    lang="ta"
                                    >{{ row.name_ta }}</span
                                >
                            </template>
                            <template v-else>{{ cell(row, column) }}</template>
                        </td>
                        <td class="px-4 py-3 text-right whitespace-nowrap">
                            <Button
                                size="sm"
                                variant="ghost"
                                :aria-label="t('Edit')"
                                @click="openEdit(row)"
                                ><Pencil class="size-4"
                            /></Button>
                            <Button
                                size="sm"
                                variant="ghost"
                                :aria-label="t('Delete')"
                                @click="confirmDelete = row"
                                ><Trash2 class="size-4"
                            /></Button>
                        </td>
                    </tr>
                    <tr v-if="rows.data.length === 0">
                        <td
                            :colspan="definition.columns.length + 1"
                            class="px-4 py-10 text-center text-muted-foreground"
                        >
                            {{
                                search
                                    ? t('No matches. Try another word.')
                                    : t('Nothing here yet.')
                            }}
                            <button
                                v-if="!search"
                                type="button"
                                class="font-semibold text-primary underline"
                                @click="openAdd"
                            >
                                {{ t('Add the first one') }}
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <nav
            v-if="rows.last_page > 1"
            class="flex flex-wrap justify-center gap-1"
            :aria-label="t('Pages')"
        >
            <Button
                v-for="link in rows.links"
                :key="link.label"
                size="sm"
                :variant="link.active ? 'default' : 'outline'"
                :disabled="!link.url"
                @click="
                    link.url &&
                    router.get(
                        link.url,
                        {},
                        { preserveScroll: true, preserveState: true },
                    )
                "
                ><span v-html="link.label"
            /></Button>
        </nav>
    </div>

    <Dialog v-model:open="open">
        <DialogContent class="max-h-[90svh] overflow-y-auto sm:max-w-2xl">
            <DialogHeader>
                <DialogTitle>{{
                    editing
                        ? t('Edit :thing', {
                              thing: t(definition.singular).toLowerCase(),
                          })
                        : t('Add :thing', {
                              thing: t(definition.singular).toLowerCase(),
                          })
                }}</DialogTitle>
                <DialogDescription v-if="!editing && nextCode">{{
                    t('It will get code :code unless you type your own.', {
                        code: nextCode,
                    })
                }}</DialogDescription>
            </DialogHeader>
            <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="submit">
                <div
                    v-for="field in definition.fields"
                    :key="field.key"
                    class="grid gap-1.5"
                    :class="
                        field.wide ||
                        field.type === 'textarea' ||
                        field.type === 'checkbox'
                            ? 'sm:col-span-2'
                            : ''
                    "
                >
                    <Label
                        v-if="field.type === 'checkbox'"
                        :for="`f-${field.key}`"
                        class="flex items-center gap-2"
                    >
                        <Checkbox
                            :id="`f-${field.key}`"
                            :model-value="Boolean(form[field.key])"
                            @update:model-value="
                                (v) => (form[field.key] = v === true)
                            "
                        />
                        {{ t(field.label) }}
                    </Label>
                    <template v-else>
                        <Label :for="`f-${field.key}`"
                            >{{ t(field.label)
                            }}<span
                                v-if="field.required"
                                class="text-destructive"
                            >
                                *</span
                            ></Label
                        >
                        <select
                            v-if="field.type === 'select'"
                            :id="`f-${field.key}`"
                            v-model="form[field.key]"
                            class="h-9 rounded-md border border-input bg-transparent px-3 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                            :required="field.required"
                        >
                            <option v-if="!field.required" value="">
                                {{ t(field.placeholder ?? 'None') }}
                            </option>
                            <option
                                v-for="[value, label] in field.options"
                                :key="value"
                                :value="value"
                                :disabled="editing?.id === value"
                            >
                                {{ t(label) }}
                            </option>
                        </select>
                        <textarea
                            v-else-if="field.type === 'textarea'"
                            :id="`f-${field.key}`"
                            v-model="form[field.key] as string"
                            rows="3"
                            class="rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                        />
                        <Input
                            v-else
                            :id="`f-${field.key}`"
                            v-model="form[field.key] as string"
                            :type="
                                field.type === 'number' ||
                                field.type === 'money'
                                    ? 'number'
                                    : 'text'
                            "
                            :step="
                                field.type === 'money'
                                    ? '0.01'
                                    : field.type === 'number'
                                      ? '1'
                                      : undefined
                            "
                            :inputmode="
                                field.type === 'money'
                                    ? 'decimal'
                                    : field.inputmode
                            "
                            :lang="field.lang"
                            :required="field.required"
                            :placeholder="
                                field.key === 'code' && !editing && nextCode
                                    ? nextCode
                                    : field.placeholder
                            "
                            :class="
                                field.upper || field.key === 'code'
                                    ? 'uppercase'
                                    : ''
                            "
                        />
                        <p
                            v-if="field.hint"
                            class="text-xs text-muted-foreground"
                        >
                            {{ t(field.hint) }}
                        </p>
                    </template>
                    <InputError :message="form.errors[field.key]" />
                </div>
                <DialogFooter class="sm:col-span-2">
                    <Button
                        type="button"
                        variant="outline"
                        @click="open = false"
                        >{{ t('Cancel') }}</Button
                    >
                    <Button
                        type="submit"
                        :disabled="form.processing"
                        data-test="save-record"
                        >{{ t('Save') }}</Button
                    >
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog
        :open="!!confirmDelete"
        @update:open="(v) => !v && (confirmDelete = null)"
    >
        <DialogContent>
            <DialogHeader>
                <DialogTitle>{{
                    t('Delete :name?', {
                        name: String(confirmDelete?.[nameColumn] ?? ''),
                    })
                }}</DialogTitle>
                <DialogDescription>{{
                    t(
                        'Only records that are not used anywhere can be deleted. If it is in use, untick "Active" instead.',
                    )
                }}</DialogDescription>
            </DialogHeader>
            <DialogFooter>
                <Button variant="outline" @click="confirmDelete = null">{{
                    t('Keep it')
                }}</Button>
                <Button
                    variant="destructive"
                    @click="confirmDelete && remove(confirmDelete)"
                    >{{ t('Delete') }}</Button
                >
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
