export type User = {
    id: number;
    name: string;
    email: string | null;
    username?: string | null;
    role?: 'owner' | 'manager' | 'cashier';
    is_platform_admin?: boolean;
    locale?: 'en' | 'ta';
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
    permissions: string[];
    onCounter: boolean;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorConfigContent = {
    title: string;
    description: string;
    buttonText: string;
};
