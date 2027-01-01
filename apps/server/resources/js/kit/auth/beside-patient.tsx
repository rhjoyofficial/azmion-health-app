// A health worker works through the pages of a booking with the patient beside them (plan-WP-24 decision 24). The page is that of the patient;
// inside this frame it stands in the work area of the staff, because the login that reads it is the worker's.
import { createContext, useContext } from 'react';
import type { ReactNode } from 'react';

const Beside = createContext(false);

export const useBesidePatient = () => useContext(Beside);

export function BesidePatient({ children }: { children: ReactNode }) {
    return <Beside.Provider value>{children}</Beside.Provider>;
}
