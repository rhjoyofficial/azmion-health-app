// One incident (AD-29) in this frame; the page itself is kit/incidents/desk-one.tsx.
import { ConsoleIncidents } from '@/kit/incidents/desk-frame-console';
import { DeskIncident } from '@/kit/incidents/desk-one';
import type { IncidentPage } from '@/types/recording-pages';

export default function Incident(props: IncidentPage) {
    return <DeskIncident Frame={ConsoleIncidents} page={props} />;
}
