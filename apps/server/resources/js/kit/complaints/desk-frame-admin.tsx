// The complaints desk in the admin panel.
import type { ComponentProps } from 'react';
import { AdminPage } from '@/kit/layouts/admin-page';
import type { DeskFrame } from './parts';

export function AdminDesk(props: ComponentProps<DeskFrame>) {
    return <AdminPage {...props} activeKey="complaints" />;
}
