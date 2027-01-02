// The word for how far an order is: a pharmacy packs and brings, a lab takes a sample.
import type { OrderKind, OrderStatus, OrderStep } from '@/types/service-pages';

export function orderWord({
    kind,
    status,
    step,
}: {
    kind: OrderKind;
    status: OrderStatus;
    step: OrderStep | null;
}) {
    if (
        status === 'in_progress' &&
        (step === 'packed' || step === 'on_the_way')
    ) {
        return `step.${step}`;
    }

    return kind === 'medicine' && status === 'accepted'
        ? 'status.paid'
        : `status.${status}`;
}
