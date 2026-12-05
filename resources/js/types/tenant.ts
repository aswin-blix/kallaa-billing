export type StoreSummary = {
    id: string;
    name: string;
    name_ta: string | null;
    city: string | null;
};

export type LicenceSummary = {
    plan: string;
    status: 'active' | 'suspended';
    expiresOn: string;
    daysLeft: number;
    maxDevices: number;
};

/** What this kind of business needs (App\\Support\\Business\\BusinessType). */
export type BusinessFeature =
    | 'stock'
    | 'scale'
    | 'processing'
    | 'documents'
    | 'batches'
    | 'drugs';

export type BusinessSummary = {
    type: string;
    /** False until the owner has answered "What kind of business is this?". */
    chosen: boolean;
    features: BusinessFeature[];
    itemType: 'goods' | 'service';
};

export type BusinessTypeOption = { value: string; label: string; hint: string };

export type Tenant = {
    account: { id: string; name: string } | null;
    business: BusinessSummary;
    stores: StoreSummary[];
    currentStore: StoreSummary | null;
    licence: LicenceSummary | null;
};
