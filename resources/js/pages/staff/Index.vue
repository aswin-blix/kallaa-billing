<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { KeyRound, Lock, Plus, UserRound } from '@lucide/vue';
import { computed, ref } from 'vue';
import InputError from '@/components/InputError.vue';
import PasswordInput from '@/components/PasswordInput.vue';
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
import { index, store as createStaff, update } from '@/routes/staff';

type Member = {
    id: number;
    name: string;
    role: 'owner' | 'manager' | 'cashier';
    username: string | null;
    email: string | null;
    phone: string | null;
    hasPasscode: boolean;
    hasPassword: boolean;
    isActive: boolean;
    lastLoginAt: string | null;
    canEdit: boolean;
};

const props = defineProps<{
    staff: Member[];
    store: { name: string; login_code: string };
    canAddManagers: boolean;
}>();

defineOptions({
    layout: { breadcrumbs: [{ title: 'Staff', href: index() }] },
});

const { t, locale } = useTrans();

const adding = ref(false);
const newRole = ref<'cashier' | 'manager'>('cashier');
const editing = ref<Member | null>(null);
const editActive = ref(true);

const roleLabel: Record<Member['role'], string> = {
    owner: 'Owner',
    manager: 'Manager',
    cashier: 'Cashier',
};

const active = computed(() => props.staff.filter((m) => m.isActive));
const inactive = computed(() => props.staff.filter((m) => !m.isActive));

function openAdd(): void {
    newRole.value = 'cashier';
    adding.value = true;
}

function openEdit(member: Member): void {
    editActive.value = member.isActive;
    editing.value = member;
}

function lastSeen(iso: string | null): string {
    if (!iso) return t('Never logged in');

    return t('Last login :when', {
        when: new Intl.DateTimeFormat(
            locale.value === 'ta' ? 'ta-IN' : 'en-IN',
            {
                day: 'numeric',
                month: 'short',
                hour: 'numeric',
                minute: '2-digit',
            },
        ).format(new Date(iso)),
    });
}

function loginHint(member: Member): string {
    if (member.role === 'owner') return member.email ?? member.phone ?? '';
    const parts: string[] = [];
    if (member.username && member.hasPassword)
        parts.push(`${props.store.login_code} · ${member.username}`);
    if (member.hasPasscode) parts.push(t('Counter passcode'));

    return parts.join(' + ');
}
</script>

<template>
    <Head :title="t('Staff')" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-6 p-4 md:p-6">
        <header class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="text-2xl font-extrabold tracking-tight">
                    {{ t('Staff') }}
                </h1>
                <p class="text-sm text-muted-foreground">
                    {{
                        t('People who can log in to :store.', {
                            store: store.name,
                        })
                    }}
                </p>
            </div>
            <Button @click="openAdd"
                ><Plus class="size-4" />{{ t('Add staff') }}</Button
            >
        </header>

        <ul class="flex flex-col divide-y rounded-xl border bg-card shadow-xs">
            <li
                v-for="member in active"
                :key="member.id"
                class="flex flex-wrap items-center gap-4 p-4"
            >
                <span
                    class="flex size-10 items-center justify-center rounded-full bg-secondary font-bold text-primary"
                    >{{ member.name.slice(0, 1) }}</span
                >
                <div class="min-w-0 flex-1">
                    <p class="flex flex-wrap items-center gap-2 font-semibold">
                        {{ member.name }}
                        <span
                            class="rounded-full px-2 py-0.5 text-xs font-semibold"
                            :class="{
                                'bg-primary text-primary-foreground':
                                    member.role === 'owner',
                                'bg-saffron/15 text-saffron':
                                    member.role === 'manager',
                                'bg-muted text-muted-foreground':
                                    member.role === 'cashier',
                            }"
                            >{{ t(roleLabel[member.role]) }}</span
                        >
                    </p>
                    <p class="text-sm text-muted-foreground">
                        {{ loginHint(member) }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        {{ lastSeen(member.lastLoginAt) }}
                    </p>
                </div>
                <Button
                    v-if="member.canEdit"
                    size="sm"
                    variant="outline"
                    @click="openEdit(member)"
                    >{{ t('Edit') }}</Button
                >
            </li>
        </ul>

        <details v-if="inactive.length" class="rounded-xl border p-4 text-sm">
            <summary class="cursor-pointer font-semibold text-muted-foreground">
                {{ t('Switched off (:count)', { count: inactive.length }) }}
            </summary>
            <ul class="mt-3 flex flex-col gap-2">
                <li
                    v-for="member in inactive"
                    :key="member.id"
                    class="flex items-center justify-between"
                >
                    <span
                        >{{ member.name }} ·
                        {{ t(roleLabel[member.role]) }}</span
                    >
                    <Button
                        v-if="member.canEdit"
                        size="sm"
                        variant="ghost"
                        @click="openEdit(member)"
                        >{{ t('Edit') }}</Button
                    >
                </li>
            </ul>
        </details>
    </div>

    <!-- Add staff -->
    <Dialog v-model:open="adding">
        <DialogContent class="max-h-[90svh] overflow-y-auto sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ t('Add staff') }}</DialogTitle>
                <DialogDescription>{{
                    t('They will log in to :store only.', { store: store.name })
                }}</DialogDescription>
            </DialogHeader>
            <Form
                v-bind="createStaff.form()"
                v-slot="{ errors, processing }"
                class="flex flex-col gap-4"
                @success="adding = false"
            >
                <fieldset class="grid grid-cols-2 gap-2">
                    <legend class="mb-2 text-sm font-medium">
                        {{ t('Role') }}
                    </legend>
                    <label
                        v-for="role in canAddManagers
                            ? (['cashier', 'manager'] as const)
                            : (['cashier'] as const)"
                        :key="role"
                        class="flex cursor-pointer flex-col gap-1 rounded-lg border p-3 text-sm has-checked:border-primary has-checked:bg-primary/5"
                    >
                        <span class="flex items-center gap-2 font-semibold">
                            <input
                                v-model="newRole"
                                type="radio"
                                name="role"
                                :value="role"
                                class="accent-primary"
                            />
                            {{ t(roleLabel[role]) }}
                        </span>
                        <span class="text-xs text-muted-foreground">{{
                            role === 'cashier'
                                ? t('Bills at a counter with a passcode.')
                                : t(
                                      'Runs the store: staff, counters, stock and reports.',
                                  )
                        }}</span>
                    </label>
                    <InputError class="col-span-2" :message="errors.role" />
                </fieldset>

                <div class="grid gap-2">
                    <Label for="add-name">{{ t('Name') }}</Label>
                    <Input id="add-name" name="name" required />
                    <InputError :message="errors.name" />
                </div>

                <div class="grid gap-2">
                    <Label for="add-passcode" class="flex items-center gap-1.5"
                        ><KeyRound class="size-4" />{{ t('Counter passcode')
                        }}<span
                            v-if="newRole === 'manager'"
                            class="text-muted-foreground"
                            >({{ t('optional') }})</span
                        ></Label
                    >
                    <Input
                        id="add-passcode"
                        name="passcode"
                        maxlength="4"
                        autocomplete="off"
                        class="w-32 font-mono text-lg tracking-[0.3em] uppercase"
                        placeholder="K7P4"
                        :required="newRole === 'cashier'"
                    />
                    <p class="text-xs text-muted-foreground">
                        {{
                            t(
                                '4 letters or digits. Must be different from everyone else in this store.',
                            )
                        }}
                    </p>
                    <InputError :message="errors.passcode" />
                </div>

                <template v-if="newRole === 'manager'">
                    <div class="grid gap-2">
                        <Label
                            for="add-username"
                            class="flex items-center gap-1.5"
                            ><UserRound class="size-4" />{{
                                t('Username')
                            }}</Label
                        >
                        <Input
                            id="add-username"
                            name="username"
                            autocapitalize="none"
                            required
                            placeholder="meena"
                        />
                        <p class="text-xs text-muted-foreground">
                            {{
                                t(
                                    'They log in with store code :code and this username.',
                                    { code: store.login_code },
                                )
                            }}
                        </p>
                        <InputError :message="errors.username" />
                    </div>
                    <div class="grid gap-2">
                        <Label
                            for="add-password"
                            class="flex items-center gap-1.5"
                            ><Lock class="size-4" />{{ t('Password') }}</Label
                        >
                        <PasswordInput
                            id="add-password"
                            name="password"
                            required
                            autocomplete="new-password"
                        />
                        <InputError :message="errors.password" />
                    </div>
                </template>

                <div class="grid gap-2">
                    <Label for="add-phone"
                        >{{ t('Mobile number') }}
                        <span class="text-muted-foreground"
                            >({{ t('optional') }})</span
                        ></Label
                    >
                    <Input
                        id="add-phone"
                        name="phone"
                        inputmode="numeric"
                        maxlength="10"
                        placeholder="9840012345"
                    />
                    <InputError :message="errors.phone" />
                </div>

                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="adding = false"
                        >{{ t('Cancel') }}</Button
                    >
                    <Button type="submit" :disabled="processing">{{
                        t('Add staff')
                    }}</Button>
                </DialogFooter>
            </Form>
        </DialogContent>
    </Dialog>

    <!-- Edit staff -->
    <Dialog
        :open="!!editing"
        @update:open="(open) => !open && (editing = null)"
    >
        <DialogContent class="max-h-[90svh] overflow-y-auto sm:max-w-md">
            <DialogHeader>
                <DialogTitle>{{ editing?.name }}</DialogTitle>
                <DialogDescription>{{
                    editing ? t(roleLabel[editing.role]) : ''
                }}</DialogDescription>
            </DialogHeader>
            <Form
                v-if="editing"
                v-bind="update.form(editing.id)"
                v-slot="{ errors, processing }"
                class="flex flex-col gap-4"
                @success="editing = null"
            >
                <div class="grid gap-2">
                    <Label for="edit-name">{{ t('Name') }}</Label>
                    <Input
                        id="edit-name"
                        name="name"
                        :default-value="editing.name"
                        required
                    />
                    <InputError :message="errors.name" />
                </div>
                <div class="grid gap-2">
                    <Label for="edit-phone">{{ t('Mobile number') }}</Label>
                    <Input
                        id="edit-phone"
                        name="phone"
                        inputmode="numeric"
                        maxlength="10"
                        :default-value="editing.phone ?? undefined"
                    />
                    <InputError :message="errors.phone" />
                </div>
                <div class="grid gap-2">
                    <Label for="edit-passcode"
                        >{{
                            editing.hasPasscode
                                ? t('New passcode')
                                : t('Counter passcode')
                        }}
                        <span class="text-muted-foreground"
                            >({{ t('leave empty to keep') }})</span
                        ></Label
                    >
                    <Input
                        id="edit-passcode"
                        name="passcode"
                        maxlength="4"
                        autocomplete="off"
                        class="w-32 font-mono text-lg tracking-[0.3em] uppercase"
                    />
                    <InputError :message="errors.passcode" />
                </div>
                <div v-if="editing.role === 'manager'" class="grid gap-2">
                    <Label for="edit-password"
                        >{{ t('New password') }}
                        <span class="text-muted-foreground"
                            >({{ t('leave empty to keep') }})</span
                        ></Label
                    >
                    <PasswordInput
                        id="edit-password"
                        name="password"
                        autocomplete="new-password"
                    />
                    <InputError :message="errors.password" />
                </div>
                <Label
                    for="edit-active"
                    class="flex items-start gap-3 rounded-lg border p-3"
                >
                    <Checkbox id="edit-active" v-model="editActive" />
                    <span class="grid gap-0.5">
                        <span class="font-semibold">{{ t('Can log in') }}</span>
                        <span class="text-xs text-muted-foreground">{{
                            t(
                                'Untick to switch this login off. They are signed out straight away.',
                            )
                        }}</span>
                    </span>
                </Label>
                <input
                    type="hidden"
                    name="is_active"
                    :value="editActive ? 1 : 0"
                />
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        @click="editing = null"
                        >{{ t('Cancel') }}</Button
                    >
                    <Button type="submit" :disabled="processing">{{
                        t('Save')
                    }}</Button>
                </DialogFooter>
            </Form>
        </DialogContent>
    </Dialog>
</template>
