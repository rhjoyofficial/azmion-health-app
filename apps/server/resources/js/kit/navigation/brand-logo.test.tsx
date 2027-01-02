// The logo of the brand kit (version 1.0, 31 December 2026). Its rules: the name is part of the drawing and is
// never typed beside the heart; the drawing for the ground it stands on; the empty space around it stays.
import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { render, screen } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { BrandLogo } from './brand-logo';

const page = vi.hoisted(() => ({ props: {} as Record<string, unknown> }));
vi.mock('@inertiajs/react', () => ({ usePage: () => page }));

const MARK = '/brand/dorodi-mark-full-colour.svg';
const brand = (name: string, logo_url = MARK) => {
    page.props = { brand: { name, logo_url } };
};
const sources = (root: HTMLElement) =>
    [...root.querySelectorAll('img')].map((img) => img.getAttribute('src'));
const publicFile = (path: string) =>
    readFileSync(resolve(process.cwd(), 'public', path));

beforeEach(() => brand('Dorodi'));

describe('the logo of the brand kit', () => {
    it('shows the Bangla drawing with the name inside it, and types no name', () => {
        brand('দরদী');
        const { container } = render(<BrandLogo />);

        expect(sources(container)).toContain(
            '/brand/dorodi-logo-horizontal-color.svg',
        );
        expect(container.textContent).toBe('');
        expect(screen.getByRole('img', { name: 'দরদী' })).toBeVisible();
    });

    it('shows the English drawing for the English name', () => {
        const { container } = render(<BrandLogo />);

        expect(sources(container)).toContain(
            '/brand/dorodi-logo-english-horizontal-color.svg',
        );
        expect(container.textContent).toBe('');
    });

    it('stands in white alone on dark ground', () => {
        const { container } = render(<BrandLogo tone="light" />);

        expect(sources(container)).toEqual([
            '/brand/dorodi-logo-english-horizontal-white.svg',
        ]);
    });

    it('has a white drawing for the night colours, fetched only when it is seen', () => {
        const { container } = render(<BrandLogo />);
        const white = container.querySelector('img[src$="-white.svg"]');

        expect(white).toHaveClass('hidden', 'dark:block');
        expect(white).toHaveAttribute('loading', 'lazy');
    });

    it('keeps the heart alone for a narrow place, with the name as its words', () => {
        const { container } = render(<BrandLogo markOnly />);

        expect(sources(container)).toEqual([
            MARK,
            '/brand/dorodi-symbol-white.svg',
        ]);
        expect(screen.getByRole('img', { name: 'Dorodi' })).toBeVisible();
    });

    it('shows a logo that an admin uploaded beside the typed name', () => {
        brand('Dorodi', 'https://media.test/brand/logo/1');
        const { container } = render(<BrandLogo />);

        expect(sources(container)).toEqual(['https://media.test/brand/logo/1']);
        expect(container).toHaveTextContent('Dorodi');
    });

    it('types the name when an admin changed it: the drawing would say another one', () => {
        brand('Dorodi Plus');
        const { container } = render(<BrandLogo />);

        expect(sources(container)[0]).toBe(MARK);
        expect(container).toHaveTextContent('Dorodi Plus');
    });
});

describe('the files of the brand kit', () => {
    it.each([
        'favicon.svg',
        'brand/dorodi-mark-full-colour.svg',
        'brand/dorodi-logo-horizontal-color.svg',
        'brand/dorodi-logo-english-horizontal-color.svg',
    ])('%s has the two colours of the kit and none of the old ones', (path) => {
        const svg = publicFile(path).toString();

        expect(svg).toContain('#FFB81C');
        expect(svg).toContain('#0F4A3C');
        expect(svg).not.toMatch(/#0E7C74|#34B5A9|<script|href=/i);
    });

    it('the old icon file holds the three small pictures of the kit', () => {
        const ico = publicFile('favicon.ico');

        expect(ico.readUInt16LE(4)).toBe(3);
        expect([0, 1, 2].map((i) => ico.readUInt8(6 + i * 16))).toEqual([
            16, 32, 48,
        ]);
    });

    it('the phone icon is 180 wide and the link picture 1200 x 630', () => {
        const size = (png: Buffer) => [
            png.readUInt32BE(16),
            png.readUInt32BE(20),
        ];

        expect(size(publicFile('apple-touch-icon.png'))).toEqual([180, 180]);
        expect(size(publicFile('brand/og-default.png'))).toEqual([1200, 630]);
    });
});
