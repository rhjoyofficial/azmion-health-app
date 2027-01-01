// The incidents (AD-29) in this frame; the page itself is kit/incidents/desk-list.tsx.
import { AdminIncidents } from '@/kit/incidents/desk-frame-admin';
import { DeskIncidents } from '@/kit/incidents/desk-list';
import type { IncidentsPage } from '@/types/recording-pages';

export default function Incidents(props: IncidentsPage) {
    return <DeskIncidents Frame={AdminIncidents} page={props} />;
}
