import type { InertiaLinkProps } from '@inertiajs/vue3';
import type { LucideIcon } from '@lucide/vue';
import {
    Building2,
    CalendarClock,
    CloudOff,
    ClipboardCheck,
    Plus,
    QrCode,
    ArrowLeftRight,
    BadgePercent,
    Banknote,
    Boxes,
    ChartColumn,
    ClipboardList,
    Factory,
    FilePlus2,
    FileText,
    HandCoins,
    Landmark,
    History,
    LayoutDashboard,
    MonitorSmartphone,
    Moon,
    Package,
    Receipt,
    ReceiptIndianRupee,
    ReceiptText,
    Ruler,
    ShoppingCart,
    Store,
    Tag,
    Tags,
    Trash2,
    Truck,
    UserCog,
    Users,
    Wallet,
} from '@lucide/vue';
import { dashboard } from '@/routes';
import { dashboard as adminDashboard } from '@/routes/admin';
import {
    create as adminAccountsCreate,
    index as adminAccounts,
} from '@/routes/admin/accounts';
import { edit as billSettingsEdit } from '@/routes/bill-settings';
import { edit as businessTypeEdit } from '@/routes/business-type';
import {
    create as billingCreate,
    review as billingReview,
} from '@/routes/billing';
import { index as countersIndex } from '@/routes/counters';
import { index as dayClosingIndex } from '@/routes/day-closing';
import { index as expensesIndex } from '@/routes/expenses';
import { index as mastersIndex } from '@/routes/masters';
import { index as priceListsIndex } from '@/routes/price-lists';
import { index as processingIndex } from '@/routes/processing';
import { index as productsIndex } from '@/routes/products';
import { index as purchasesIndex } from '@/routes/purchases';
import { index as receiptsIndex } from '@/routes/receipts';
import { index as reorderIndex } from '@/routes/reorder';
import { index as documentsIndex } from '@/routes/documents';
import { index as einvoicesIndex } from '@/routes/einvoices';
import { create as invoicesCreate } from '@/routes/invoices';
import { index as gstIndex } from '@/routes/gst';
import { index as reportsIndex } from '@/routes/reports';
import { index as salesIndex } from '@/routes/sales';
import { index as staffIndex } from '@/routes/staff';
import {
    expiry as stockExpiry,
    index as stockIndex,
    movements as stockMovements,
} from '@/routes/stock';
import { index as adjustmentsIndex } from '@/routes/stock/adjustments';
import { index as transfersIndex } from '@/routes/transfers';
import type { BusinessFeature } from '@/types/tenant';

export type AppNavItem = {
    /** English label; translated with useTrans().t() */
    title: string;
    icon: LucideIcon;
    /** Null until the screen is built; shown with a "Soon" badge. */
    href: NonNullable<InertiaLinkProps['href']> | null;
    /** Build phase that delivers it (shown in tooltips). */
    phase?: number;
    keywords?: string;
    /** Ability from config/permissions.php; hidden when the user lacks it. */
    permission?: string;
    /** Shown only to kinds of business that need it (BusinessType features). */
    feature?: BusinessFeature;
};

export type AppNavGroup = {
    title: string;
    items: AppNavItem[];
};

const masters = 'masters.manage';

/** One menu for the sidebar, the mobile "More" sheet and the Ctrl+K search. */
export const appNavigation: AppNavGroup[] = [
    {
        title: 'Overview',
        items: [
            {
                title: 'Dashboard',
                icon: LayoutDashboard,
                href: dashboard(),
                keywords: 'home today',
            },
        ],
    },
    {
        title: 'Billing',
        items: [
            {
                title: 'New bill',
                icon: ShoppingCart,
                href: billingCreate(),
                permission: 'billing.use',
                keywords: 'pos sale invoice counter',
            },
            {
                title: 'Bills',
                icon: ReceiptText,
                href: salesIndex(),
                permission: 'billing.use',
                keywords: 'sales list invoices reprint cancel',
            },
            {
                title: 'New invoice',
                icon: FilePlus2,
                href: invoicesCreate(),
                permission: 'documents.manage',
                feature: 'documents',
                keywords:
                    'office invoice credit due date wholesale tax invoice desk',
            },
            {
                title: 'Quotes, orders & challans',
                icon: FileText,
                href: documentsIndex(),
                permission: 'documents.manage',
                feature: 'documents',
                keywords:
                    'quotation quote estimate proforma sales order delivery challan dc',
            },
            {
                title: 'Customers',
                icon: Users,
                href: mastersIndex('customers'),
                permission: masters,
                keywords: 'credit outstanding party',
            },
            {
                title: 'Price lists',
                icon: BadgePercent,
                href: priceListsIndex(),
                permission: masters,
                keywords: 'wholesale dealer rate special price discount',
            },
        ],
    },
    {
        title: 'Stock',
        items: [
            {
                title: 'Products',
                icon: Package,
                href: productsIndex(),
                permission: masters,
                keywords: 'items catalogue price barcode bulk upload excel',
            },
            {
                title: 'Stock balance',
                icon: Boxes,
                href: stockIndex(),
                permission: 'stock.manage',
                feature: 'stock',
                keywords: 'inventory low stock',
            },
            {
                title: 'Stock movements',
                icon: History,
                href: stockMovements(),
                permission: 'stock.manage',
                feature: 'stock',
                keywords: 'ledger history in out',
            },
            {
                title: 'Expiry',
                icon: CalendarClock,
                href: stockExpiry(),
                permission: 'stock.manage',
                feature: 'batches',
                keywords: 'batch expired expiring near expiry medicine mrp',
            },
            {
                title: 'Purchases',
                icon: Truck,
                href: purchasesIndex(),
                permission: 'stock.manage',
                keywords: 'buy supplier bill',
            },
            {
                title: 'Stock counts',
                icon: ClipboardCheck,
                href: adjustmentsIndex({ query: { kind: 'count' } }),
                permission: 'stock.manage',
                feature: 'stock',
                keywords: 'physical count audit shelf adjust correct',
            },
            {
                title: 'Reorder',
                icon: ShoppingCart,
                href: reorderIndex(),
                permission: 'stock.manage',
                feature: 'stock',
                keywords: 'low stock buy order suggestion supplier',
            },
            {
                title: 'Wastage',
                icon: Trash2,
                href: adjustmentsIndex({ query: { kind: 'wastage' } }),
                permission: 'stock.manage',
                feature: 'stock',
                keywords: 'damaged expired spoiled',
            },
            {
                title: 'Processing / yield',
                icon: Factory,
                href: processingIndex(),
                permission: 'stock.manage',
                feature: 'processing',
                keywords: 'convert raw material',
            },
            {
                title: 'Transfers',
                icon: ArrowLeftRight,
                href: transfersIndex(),
                permission: 'stock.manage',
                feature: 'stock',
                keywords: 'move between stores',
            },
        ],
    },
    {
        title: 'Cash',
        items: [
            {
                title: 'Offline bills to check',
                icon: CloudOff,
                href: billingReview(),
                permission: 'billing.review',
                keywords: 'offline sync held conflict review',
            },
            {
                title: 'E-invoices',
                icon: QrCode,
                href: einvoicesIndex(),
                permission: 'billing.review',
                keywords: 'einvoice e-invoice irn qr gst b2b',
            },
            {
                title: 'Receive payment',
                icon: HandCoins,
                href: receiptsIndex(),
                permission: 'billing.use',
                keywords: 'receive pay money credit due receipt',
            },
            {
                title: 'Expenses',
                icon: Wallet,
                href: expensesIndex(),
                permission: 'cash.manage',
                keywords: 'spend cost',
            },
            {
                title: 'Day closing',
                icon: Moon,
                href: dayClosingIndex(),
                permission: 'cash.manage',
                keywords: 'cash drawer count close',
            },
        ],
    },
    {
        title: 'Reports',
        items: [
            {
                title: 'Reports',
                icon: ChartColumn,
                href: reportsIndex(),
                permission: 'reports.view',
                keywords: 'profit loss gst summary',
            },
            {
                title: 'GST filing',
                icon: Landmark,
                href: gstIndex(),
                permission: 'reports.view',
                keywords:
                    'gst gstr gstr1 gstr3b gstr2b return tax input credit itc hsn',
            },
        ],
    },
    {
        title: 'Masters',
        items: [
            {
                title: 'Categories',
                icon: Tags,
                href: mastersIndex('categories'),
                permission: masters,
            },
            {
                title: 'Brands',
                icon: Tag,
                href: mastersIndex('brands'),
                permission: masters,
            },
            {
                title: 'Units',
                icon: Ruler,
                href: mastersIndex('units'),
                permission: masters,
                keywords: 'kg gram litre',
            },
            {
                title: 'Suppliers',
                icon: ClipboardList,
                href: mastersIndex('suppliers'),
                permission: masters,
                keywords: 'vendor party',
            },
            {
                title: 'Payment methods',
                icon: Banknote,
                href: mastersIndex('payment-methods'),
                permission: masters,
                keywords: 'upi cash card gpay phonepe',
            },
            {
                title: 'Expense categories',
                icon: Receipt,
                href: mastersIndex('expense-categories'),
                permission: masters,
                keywords: 'rent electricity salary',
            },
        ],
    },
    {
        title: 'Store',
        items: [
            {
                title: 'Staff',
                icon: UserCog,
                href: staffIndex(),
                permission: 'staff.manage',
                keywords: 'cashier manager passcode login users',
            },
            {
                title: 'Bill settings',
                icon: ReceiptIndianRupee,
                href: billSettingsEdit(),
                permission: 'settings.store',
                keywords: 'upi qr receipt printer thermal weighing scale',
            },
            {
                title: 'Business type',
                icon: Store,
                href: businessTypeEdit(),
                permission: 'settings.store',
                keywords:
                    'kind of business shop services wholesale medical grocery setup',
            },
            {
                title: 'Counters',
                icon: MonitorSmartphone,
                href: countersIndex(),
                permission: 'counters.manage',
                keywords: 'device tablet browser approve billing desk',
            },
        ],
    },
];

/** The platform admin's own menu (they never see shop pages). */
export const adminNavigation: AppNavGroup[] = [
    {
        title: 'Platform',
        items: [
            {
                title: 'Admin overview',
                icon: LayoutDashboard,
                href: adminDashboard(),
                keywords: 'licences expiring usage',
            },
            {
                title: 'Accounts',
                icon: Building2,
                href: adminAccounts(),
                keywords: 'customers shops stores owners',
            },
            {
                title: 'New account',
                icon: Plus,
                href: adminAccountsCreate(),
                keywords: 'add customer shop setup',
            },
        ],
    },
];

/** Menu groups with items the user is allowed to see. */
export function visibleNavigation(
    permissions: string[],
    isPlatformAdmin = false,
    features: BusinessFeature[] | null = null,
): AppNavGroup[] {
    if (isPlatformAdmin) {
        return adminNavigation;
    }

    return appNavigation
        .map((group) => ({
            ...group,
            items: group.items.filter(
                (item) =>
                    (!item.permission ||
                        permissions.includes(item.permission)) &&
                    (!item.feature ||
                        features === null ||
                        features.includes(item.feature)),
            ),
        }))
        .filter((group) => group.items.length > 0);
}
