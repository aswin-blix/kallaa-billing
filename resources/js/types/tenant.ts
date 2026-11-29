export type StoreSummary = {
    id: string;
    name: string;
    name_ta: string | null;
    login_code: string;
    city: string | null;
};

export type LicenceSummary = {
    plan: string;
    status: 'active' | 'suspended';
    expiresOn: string;
    daysLeft: number;
    maxDevices: number;
};

export type Tenant = {
    account: { id: string; name: string } | null;
    stores: StoreSummary[];
    currentStore: StoreSummary | null;
    licence: LicenceSummary | null;
};
