// The incidents in the admin panel.
import type { ComponentProps } from 'react';
import type { DeskFrame } from '@/kit/complaints/parts';
import { AdminPage } from '@/kit/layouts/admin-page';

export function AdminIncidents(props: ComponentProps<DeskFrame>) {
    return <AdminPage {...props} activeKey="incidents" />;
}
