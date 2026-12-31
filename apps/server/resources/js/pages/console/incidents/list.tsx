// The incidents (AD-29) in this frame; the page itself is kit/incidents/desk-list.tsx.
import { ConsoleIncidents } from '@/kit/incidents/desk-frame-console';
import { DeskIncidents } from '@/kit/incidents/desk-list';
import type { IncidentsPage } from '@/types/recording-pages';

export default function Incidents(props: IncidentsPage) {
    return <DeskIncidents Frame={ConsoleIncidents} page={props} />;
}
