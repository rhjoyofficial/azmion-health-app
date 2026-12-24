<?php

declare(strict_types=1);

namespace App\Core\Directory;

use App\Core\Http\InvalidListQuery;
use InvalidArgumentException;

/**
 * The public read of doctors: what a guest may see of them, and nothing else (shared base of WP-10 and WP-11;
 * plan-WP-10 decision 27, FR-DOC-07, FR-BKG-01, FR-BKG-04). The public website (WP-10) and the patient web (WP-12)
 * read doctors ONLY through this contract; the Doctors module (WP-11) binds the adapter behind it. Core binds
 * EmptyDoctorDirectory with bindIf, so a build without the adapter shows no doctor at all (fail closed) and a
 * module's binding wins whichever provider registers first.
 *
 * Every implementation keeps every rule below. tests/Support/DoctorDirectoryContract.php is the reusable test set:
 * run it against each binding.
 *
 * WHO IS PUBLIC
 * - Only doctors a guest may see (BR-03: registered, approved, credentials in date, bookable). A doctor who is not
 *   public is in no list, no option, no id feed, and find() answers null for it.
 * - find() answers null for every other value too, with NO difference between "unknown" and "hidden", and it never
 *   aborts and never throws for a value it cannot read. Version 1 has no slug column: a value that is not a doctor
 *   id is simply not found (null).
 *
 * LANGUAGE
 * - Every method takes the locale of the page (`bn` or `en`) and returns its texts in that language. Where a text
 *   exists only in the other language, that one is returned; where it exists in neither, null.
 *
 * ORDER (list)
 * - Soonest free time first, then name, then id as the tie-break. Doctors with no free time come last (among
 *   themselves: by name, then id). With `availableFrom` set, "soonest" is the first free time on or after that day.
 * - The order is FRESH on every request: computed from the data as it is now, never from a cached id list.
 *
 * PAGING (list)
 * - By cursor, in both directions: a page carries `nextCursor` and `prevCursor`, each null at its end of the list.
 *   A cursor is an opaque string to the caller.
 * - `$limit` is 1 to 48 (MIN_LIMIT, MAX_LIMIT). Another number is a mistake in the caller: InvalidArgumentException.
 * - `$cursor` comes from the address a visitor typed. A crafted or stale cursor makes list() either return the
 *   first page or throw App\Core\Http\InvalidListQuery. It never raises anything else (never a 500).
 * - A cursor is made of the signs A-Z, a-z, 0-9, `-` and `_`, never more than MAX_CURSOR of them: a caller may refuse
 *   everything else before it asks, and must refuse nothing that fits.
 *
 * FILTERS (list; DoctorFilters, every value validated by the caller before it arrives)
 * - `q` is plain text matched against the name AS A LITERAL: `%`, `_` and the escape character are escaped, never
 *   read as wildcards.
 * - `speciality` (a slug) matches ANY speciality of the doctor, not only the primary one.
 * - `feeMinTaka` and `feeMaxTaka` are held against `feeFromTaka`.
 * - `sex` is a value from options(): `female` and `male` only. `other` is never offered; a doctor with `other`
 *   stands in the plain list and in every other filter.
 * - `availableFrom` (the start of a Dhaka day, as a UTC moment) means: has a free time on or after that day.
 *
 * COST
 * - One query for the page plus at most one per relation (specialities, qualifications, fees, photos). Never a
 *   query per row.
 *
 * VALUES
 * - Fees are whole taka (integers). `feeFromTaka` is the lowest scheduled fee, or null.
 * - Times are UTC. `nextFreeAt` is null when the doctor has no free time listed: never an invented time (FR-BKG-04).
 * - `isSample` is true for sample doctors (their BMDC numbers read `SAMPLE-...`).
 * - Photo addresses are same-origin paths or null.
 * - `sex` is in the card for the filter only: DoctorCard::toArray() never sends it.
 * - NEVER in the contract: the contact phone, a credential fact beyond the BMDC number, the status history,
 *   anything about a document.
 */
interface PublicDoctorDirectory
{
    public const int MIN_LIMIT = 1;

    public const int MAX_LIMIT = 48;

    /** The most signs of a cursor. It holds the name of a doctor, up to 120 signs of any script. */
    public const int MAX_CURSOR = 2_000;

    /**
     * One page of public doctors in the contract's order.
     *
     * @param  string|null  $cursor  a `nextCursor` or `prevCursor` of an earlier page of the same filters; null = the first page
     * @param  int  $limit  cards on the page, MIN_LIMIT to MAX_LIMIT
     *
     * @throws InvalidListQuery a cursor this directory did not issue or can no longer use (it may also answer the first page)
     * @throws InvalidArgumentException a limit outside MIN_LIMIT to MAX_LIMIT
     */
    public function list(DoctorFilters $filters, string $locale, ?string $cursor, int $limit): DoctorPage;

    /**
     * The public profile of one doctor, or null: for an unknown id, a doctor a guest may not see, and a value that
     * is not an id at all, alike.
     */
    public function find(string $idOrSlug, string $locale): ?DoctorProfile;

    /**
     * What the filters of the list offer: only specialities that have at least one public doctor, the languages
     * in use among public doctors, and the sexes in use among `female` and `male`.
     */
    public function options(string $locale): DirectoryOptions;

    /**
     * The id of every public doctor, for the sitemap. May be a generator: read it once, in chunks.
     *
     * @return iterable<string>
     */
    public function publicIds(): iterable;
}
