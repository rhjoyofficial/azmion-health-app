// One incident (AD-29) in this frame; the page itself is kit/incidents/desk-one.tsx.
import { AdminIncidents } from '@/kit/incidents/desk-frame-admin';
import { DeskIncident } from '@/kit/incidents/desk-one';
import type { IncidentPage } from '@/types/recording-pages';

export default function Incident(props: IncidentPage) {
    return <DeskIncident Frame={AdminIncidents} page={props} />;
}
