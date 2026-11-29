<script setup lang="ts">
import { Form, Head, router } from '@inertiajs/vue3';
import {
    Clock,
    KeyRound,
    MonitorSmartphone,
    Store,
    UserRound,
} from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import InputError from '@/components/InputError.vue';
import PasskeyVerify from '@/components/PasskeyVerify.vue';
import PasswordInput from '@/components/PasswordInput.vue';
import TextLink from '@/components/TextLink.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { useTrans } from '@/composables/useTrans';
import { forgetOfflineData } from '@/lib/offline/serviceWorker';
import { store as requestCounter } from '@/routes/counter-requests';
import {
    passcode as passcodeLogin,
    staff as staffLogin,
    store as ownerLogin,
} from '@/routes/login';
import { request } from '@/routes/password';

defineOptions({
    layout: {
        title: 'Log in to Kallaa Billing',
        description: 'Choose how you log in.',
    },
});

type CounterState = {
    status: 'approved' | 'pending';
    name: string;
    code: string | null;
    storeName: string | null;
    storeNameTa: string | null;
    storeCode: string | null;
} | null;

const props = defineProps<{
    status?: string;
    canResetPassword: boolean;
    counter: CounterState;
}>();

const { t, locale } = useTrans();

type Tab = 'counter' | 'staff' | 'owner';
const tabs: { id: Tab; label: string; hint: string; icon: typeof Store }[] = [
    {
        id: 'counter',
        label: 'Counter',
        hint: 'Cashier passcode',
        icon: MonitorSmartphone,
    },
    {
        id: 'staff',
        label: 'Store staff',
        hint: 'Store code + username',
        icon: Store,
    },
    { id: 'owner', label: 'Owner', hint: 'Email or mobile', icon: UserRound },
];

const TAB_KEY = 'kallaa.loginTab';
const tab = ref<Tab>(props.counter ? 'counter' : 'staff');

onMounted(() => {
    // Logged out (or the session ended): drop the offline copy of the last user's billing page.
    void forgetOfflineData();
    try {
        const saved = localStorage.getItem(TAB_KEY) as Tab | null;
        if (saved && !props.counter && tabs.some((x) => x.id === saved)) {
            tab.value = saved;
        }
    } catch {
        // Private mode or blocked storage: keep the default tab.
    }
});

watch(tab, (value) => {
    try {
        localStorage.setItem(TAB_KEY, value);
    } catch {
        // ignore
    }
});

const storeLabel = computed(() =>
    props.counter
        ? (locale.value === 'ta' && props.counter.storeNameTa) ||
          props.counter.storeName
        : '',
);

const passcode = ref('');
const passcodeError = ref<string | undefined>();
const passcodeBusy = ref(false);

function submitPasscode(): void {
    if (passcode.value.length !== 4 || passcodeBusy.value) {
        return;
    }

    passcodeBusy.value = true;
    router.post(
        passcodeLogin(),
        { passcode: passcode.value.toUpperCase() },
        {
            onError: (errors) => {
                passcodeError.value = errors.passcode;
                passcode.value = '';
            },
            onFinish: () => (passcodeBusy.value = false),
        },
    );
}

watch(passcode, (value) => {
    if (value.length === 4) {
        submitPasscode();
    } else if (value.length > 0) {
        passcodeError.value = undefined;
    }
});
</script>

<template>
    <Head :title="t('Log in')" />

    <div
        v-if="status === 'counter-requested'"
        class="mb-2 rounded-lg border border-primary/30 bg-primary/10 p-3 text-center text-sm font-medium text-primary"
    >
        {{ t('Request sent. Ask your store manager to approve this counter.') }}
    </div>
    <div
        v-else-if="status"
        class="mb-2 text-center text-sm font-medium text-primary"
    >
        {{ status }}
    </div>

    <div
        class="grid grid-cols-3 gap-1 rounded-xl border bg-muted p-1"
        role="tablist"
        :aria-label="t('How do you log in?')"
    >
        <button
            v-for="item in tabs"
            :id="`tab-${item.id}`"
            :key="item.id"
            type="button"
            role="tab"
            :aria-selected="tab === item.id"
            :aria-controls="`panel-${item.id}`"
            class="flex flex-col items-center gap-0.5 rounded-lg px-2 py-2 text-xs font-bold transition focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
            :class="
                tab === item.id
                    ? 'bg-card text-foreground shadow-sm'
                    : 'text-muted-foreground hover:text-foreground'
            "
            @click="tab = item.id"
        >
            <component :is="item.icon" class="size-4" />
            {{ t(item.label) }}
            <span class="text-[10px] font-medium opacity-70">{{
                t(item.hint)
            }}</span>
        </button>
    </div>

    <!-- Counter: passcode on an approved counter, or ask to become one -->
    <section
        v-if="tab === 'counter'"
        id="panel-counter"
        role="tabpanel"
        aria-labelledby="tab-counter"
        class="flex flex-col gap-5"
    >
        <template v-if="counter?.status === 'approved'">
            <div class="rounded-xl border bg-card p-4 text-center">
                <p
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    {{ t('Counter') }} {{ counter.code }}
                </p>
                <p class="text-lg font-bold">{{ storeLabel }}</p>
                <p class="text-sm text-muted-foreground">{{ counter.name }}</p>
            </div>
            <div class="flex flex-col items-center gap-3">
                <Label for="passcode" class="flex items-center gap-1.5"
                    ><KeyRound class="size-4" />{{
                        t('Enter your 4-character passcode')
                    }}</Label
                >
                <InputOTP
                    id="passcode"
                    v-model="passcode"
                    :maxlength="4"
                    pattern="^[a-zA-Z0-9]+$"
                    :disabled="passcodeBusy"
                    autofocus
                    data-test="passcode-input"
                >
                    <InputOTPGroup>
                        <InputOTPSlot
                            v-for="index in 4"
                            :key="index"
                            :index="index - 1"
                            class="size-14 text-2xl font-bold uppercase"
                        />
                    </InputOTPGroup>
                </InputOTP>
                <InputError :message="passcodeError" class="text-center" />
                <Spinner v-if="passcodeBusy" />
            </div>
        </template>

        <div
            v-else-if="counter?.status === 'pending'"
            class="flex flex-col items-center gap-3 rounded-xl border bg-card p-5 text-center"
        >
            <Clock class="size-8 text-saffron" />
            <p class="font-bold">{{ t('Waiting for approval') }}</p>
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'Ask the manager of :store to approve “:name” under Counters. Then reload this page.',
                        { store: storeLabel ?? '', name: counter.name },
                    )
                }}
            </p>
            <Button variant="outline" type="button" @click="router.reload()">{{
                t('Check again')
            }}</Button>
        </div>

        <Form
            v-else
            v-bind="requestCounter.form()"
            v-slot="{ errors, processing }"
            class="flex flex-col gap-4"
        >
            <p class="text-sm text-muted-foreground">
                {{
                    t(
                        'This browser is not a billing counter yet. Enter your store code and a name for this counter. Your manager will approve it.',
                    )
                }}
            </p>
            <div class="grid gap-2">
                <Label for="request_store_code">{{ t('Store code') }}</Label>
                <Input
                    id="request_store_code"
                    name="store_code"
                    required
                    autocomplete="off"
                    class="font-mono uppercase"
                    placeholder="SKS1"
                />
                <InputError :message="errors.store_code" />
            </div>
            <div class="grid gap-2">
                <Label for="counter_name">{{ t('Counter name') }}</Label>
                <Input
                    id="counter_name"
                    name="counter_name"
                    required
                    :placeholder="t('Front desk')"
                />
                <InputError :message="errors.counter_name" />
            </div>
            <Button type="submit" class="w-full" :disabled="processing"
                ><Spinner v-if="processing" />{{
                    t('Ask to become a counter')
                }}</Button
            >
        </Form>
    </section>

    <!-- Store staff: store code + username + password -->
    <section
        v-else-if="tab === 'staff'"
        id="panel-staff"
        role="tabpanel"
        aria-labelledby="tab-staff"
    >
        <Form
            v-bind="staffLogin.form()"
            :reset-on-success="['password']"
            v-slot="{ errors, processing }"
            class="flex flex-col gap-4"
        >
            <div class="grid gap-2">
                <Label for="store_code">{{ t('Store code') }}</Label>
                <Input
                    id="store_code"
                    name="store_code"
                    required
                    autocomplete="organization"
                    class="font-mono uppercase"
                    placeholder="SKS1"
                    :default-value="counter?.storeCode ?? undefined"
                />
                <InputError :message="errors.store_code" />
            </div>
            <div class="grid gap-2">
                <Label for="username">{{ t('Username') }}</Label>
                <Input
                    id="username"
                    name="username"
                    required
                    autocomplete="username"
                    autocapitalize="none"
                    placeholder="ravi"
                />
                <InputError :message="errors.username" />
            </div>
            <div class="grid gap-2">
                <Label for="staff_password">{{ t('Password') }}</Label>
                <PasswordInput
                    id="staff_password"
                    name="password"
                    required
                    autocomplete="current-password"
                    :placeholder="t('Password')"
                />
                <InputError :message="errors.password" />
            </div>
            <Button
                type="submit"
                class="mt-2 w-full"
                :disabled="processing"
                data-test="staff-login-button"
                ><Spinner v-if="processing" />{{ t('Log in') }}</Button
            >
        </Form>
    </section>

    <!-- Owner / admin: email or mobile + password -->
    <section
        v-else
        id="panel-owner"
        role="tabpanel"
        aria-labelledby="tab-owner"
        class="flex flex-col gap-4"
    >
        <PasskeyVerify />
        <Form
            v-bind="ownerLogin.form()"
            :reset-on-success="['password']"
            v-slot="{ errors, processing }"
            class="flex flex-col gap-4"
        >
            <div class="grid gap-2">
                <Label for="email">{{ t('Email or mobile number') }}</Label>
                <Input
                    id="email"
                    type="text"
                    name="email"
                    required
                    autocomplete="username"
                    inputmode="email"
                    placeholder="owner@shop.in / 98400 12345"
                />
                <InputError :message="errors.email" />
            </div>
            <div class="grid gap-2">
                <div class="flex items-center justify-between">
                    <Label for="password">{{ t('Password') }}</Label>
                    <TextLink
                        v-if="canResetPassword"
                        :href="request()"
                        class="text-sm"
                        >{{ t('Forgot your password?') }}</TextLink
                    >
                </div>
                <PasswordInput
                    id="password"
                    name="password"
                    required
                    autocomplete="current-password"
                    :placeholder="t('Password')"
                />
                <InputError :message="errors.password" />
            </div>
            <Label for="remember" class="flex items-center gap-3">
                <Checkbox id="remember" name="remember" />
                <span>{{ t('Remember me') }}</span>
            </Label>
            <Button
                type="submit"
                class="w-full"
                :disabled="processing"
                data-test="login-button"
                ><Spinner v-if="processing" />{{ t('Log in') }}</Button
            >
        </Form>
    </section>
</template>
