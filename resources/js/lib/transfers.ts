/** Labels (translation keys) and badge colours for transfer statuses. */
export const transferStatus: Record<string, { label: string; tone: string }> = {
    in_transit: {
        label: 'In transit',
        tone: 'bg-amber-100 text-amber-900 dark:bg-amber-500/15 dark:text-amber-300',
    },
    received: { label: 'Received', tone: 'bg-primary/10 text-primary' },
    cancelled: {
        label: 'Cancelled',
        tone: 'bg-destructive/10 text-destructive',
    },
};
