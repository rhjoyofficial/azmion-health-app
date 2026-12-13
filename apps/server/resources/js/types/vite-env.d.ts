/// <reference types="vite/client" />

interface ImportMetaEnv {
    /** 'true' only for the gallery build (plan-WP-06 R11). */
    readonly VITE_DEV_UI_KIT?: string;
}
