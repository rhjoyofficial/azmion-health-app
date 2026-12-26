// How big a page of a paper can be shown, in percent of its frame. The patient and the doctor read in two
// viewers, because they may do different things there, and both make a page bigger by the same steps.
export const ZOOM_STEPS = [100, 150, 200, 300] as const;

export type ZoomStep = (typeof ZOOM_STEPS)[number];
