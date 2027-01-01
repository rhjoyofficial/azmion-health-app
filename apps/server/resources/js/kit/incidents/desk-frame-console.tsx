// The incidents in the console, for a supervisor. A file of its own: a page of the admin panel must not carry the menu of the console.
import type { ComponentProps } from 'react';
import { ConsoleDesk } from '@/kit/complaints/desk-frame-console';
import type { DeskFrame } from '@/kit/complaints/parts';

export function ConsoleIncidents(props: ComponentProps<DeskFrame>) {
    return <ConsoleDesk {...props} activeKey="incidents" />;
}
