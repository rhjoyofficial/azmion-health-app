// The colour of a state of an order on the pages of the office.
import type { OrderStatus } from '@/types/service-pages';

export const ORDER_TONE = {
    requested: 'warning',
    accepted: 'info',
    scheduled: 'info',
    in_progress: 'info',
    completed: 'success',
    cancelled: 'neutral',
    rejected: 'neutral',
} as const satisfies Record<OrderStatus, string>;
