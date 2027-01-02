<?php

declare(strict_types=1);

use Tests\Architecture\Support\ListOrderScan;
use Tests\Architecture\Support\SourceScan;

/*
 * Rows of one moment have no order of their own: with pages, or with "the first fifty", one of them is shown twice and another never.
 * So whoever reads a piece of a list sorts by the id last, in the direction of the column before it. ListQuery does it by itself;
 * everything else is found here. Jobs and commands are left out: what one run leaves over, the next one takes.
 */

/**
 * Reads that are in order without an id, each with its reason.
 *
 * @return array<string, string> "file what the scan says" => reason
 */
function listsInOrderWithoutAnId(): array
{
    $pieces = 'work in pieces, called by a job: what one run leaves over, the next one takes';
    $elsewhere = 'the order stands with the query it is given, and ends with the id';

    $number = 'each number stands once in its history';
    $slug = 'a slug stands once in its kind and language, and the order ends with it in the direction of the column before';
    $counts = 'counts the rows, shows none';

    return [
        'app/Core/Http/ListQuery.php ends with (not written here)' => 'adds the key of the model itself (ListQueryTest)',
        'app/Core/Desk/DeskCount.php ends with (not written here)' => $counts,
        'app/Core/Notify/FollowUps.php ends with created_at' => $pieces,
        'app/Core/Notify/LateRows.php ends with 1' => $pieces,
        'app/Core/Notify/LateRows.php no order' => $pieces,
        'app/Modules/AI/Support/TalkText.php ends with seq' => 'a speaker has each number once in a talk',
        'app/Modules/Admin/Actions/Incidents/ShowIncident.php ends with seq' => $number,
        'app/Modules/Admin/Actions/ListRecordingViews.php ends with v.purpose' => 'one row for each person and purpose, and both stand in the order',
        'app/Modules/Admin/Actions/ReadLiveCms.php ends with l.slug' => $slug,
        'app/Modules/Admin/Actions/ReadLiveCms.php no order' => $slug,
        'app/Modules/Admin/Support/CmsPages.php ends with version' => $number,
        'app/Modules/Booking/Actions/NoShow/CheckNoShows.php ends with assigned_at' => $pieces,
        'app/Modules/Booking/Actions/NoShow/CheckNoShows.php ends with scheduled_start' => $pieces,
        'app/Modules/Booking/Actions/Queue/RunQueue.php ends with entered_at' => $pieces,
        'app/Modules/Booking/Actions/Queue/RunQueue.php ends with max_wait_until' => $pieces,
        'app/Modules/Booking/Actions/Referrals/ExpireReferrals.php ends with expires_at' => $pieces,
        'app/Modules/Booking/Support/WaitEstimate.php ends with ended_at' => 'one number out of the last waits, no row is shown',
        'app/Modules/Calls/Actions/Recording/KeepRecording.php ends with piece_no' => $number,
        'app/Modules/Calls/Actions/Room/DecideOverdue.php ends with created_at' => $pieces,
        'app/Modules/Calls/Actions/Room/DecideOverdue.php ends with decide_until' => $pieces,
        'app/Modules/Calls/DataRights/ForgetWishes.php no order' => $pieces,
        'app/Modules/Calls/Support/Viewings.php ends with started_at' => $pieces,
        'app/Modules/DoctorPortal/Actions/Chats/GiveBackChat.php ends with sla_due_at' => $pieces,
        'app/Modules/DoctorPortal/Actions/Day/ReadMyDay.php no order' => $elsewhere.' (UnsignedPrescriptions)',
        'app/Modules/DoctorPortal/Actions/Office/ReadUnfinished.php no order' => $elsewhere.' (UnsignedPrescriptions)',
        'app/Modules/Doctors/Support/DoctorDirectoryQuery.php no order' => $elsewhere.' (order())',
        'app/Modules/Education/Support/ShowableVideo.php no order' => $elsewhere.' (newest())',
        'app/Modules/Foundation/Backups/RestoreCheck.php no order' => 'takes files by chance, on purpose',
        'app/Modules/Foundation/Support/EmergencyReviews.php ends with expires_at' => $pieces,
        'app/Modules/Payments/Gateway/PaymentDiary.php no order' => $counts,
        'app/Modules/Payments/Http/Support/WaitingRows.php no order' => $elsewhere.' (asked(): the smallest id of each request)',
        'app/Modules/Payments/Http/Support/WalletPages.php no order' => $elsewhere.' (the first line of payouts())',
        'app/Modules/Payments/Support/CheckPlan.php ends with next_check_at' => $pieces,
        'app/Modules/Perks/Actions/FillCredits.php ends with c.ended_at' => $pieces,
        'app/Modules/Prescriptions/Actions/Medicines/SearchMedicines.php ends with brand_name' => 'each name once (DISTINCT)',
        'app/Modules/Support/Actions/Complaints/ComplaintLines.php ends with seq' => $number,
        'app/Modules/Support/Actions/Notices/UnreadNotices.php no order' => $counts,
        'app/Modules/Support/Actions/Texts/ReadText.php ends with version' => $number,
        'app/Modules/Support/Support/LateComplaintsCheck.php ends with due_at' => $counts,
        'app/Modules/Vault/Support/RedrawFunnel.php no order' => 'a funnel of the cache, no list',
    ];
}

test('the scan names every planted list in a loose order, and none that is firm', function (): void {
    $fixture = dirname(__DIR__).'/Fixtures/Architecture/ListOrders.php';
    $marked = static fn (string $mark): array => array_keys(array_filter(file($fixture) ?: [], static fn (string $line): bool => str_ends_with(rtrim($line), "; // {$mark}")));
    $named = array_map(static fn (string $one): int => (int) explode(':', $one)[1] - 1, ListOrderScan::loose([$fixture]));
    sort($named);

    expect($marked('LOOSE'))->toHaveCount(14)
        ->and($marked('FIRM'))->toHaveCount(13)
        ->and($named)->toBe($marked('LOOSE'));
});

test('a piece of a list ends its order with the id, in the same direction', function (): void {
    $files = array_values(array_filter(SourceScan::serverFiles(['app'], ['app/Http/Dev']), static fn (string $file): bool => preg_match('#[/\\\\](Jobs|Console)[/\\\\]#', $file) !== 1));
    $loose = ListOrderScan::loose($files);
    $withoutLine = static fn (string $one): string => (string) preg_replace('/:\d+ /', ' ', $one, 1);
    $known = listsInOrderWithoutAnId();

    expect(array_values(array_filter($loose, static fn (string $one): bool => ! isset($known[$withoutLine($one)]))))->toBe([], 'sort by the id last, in the same direction')
        // An exception that is not needed any more goes from the list.
        ->and(array_values(array_diff(array_keys($known), array_map($withoutLine, $loose))))->toBe([]);
});
