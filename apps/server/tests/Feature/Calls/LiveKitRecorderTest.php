<?php

declare(strict_types=1);

use App\Core\Time\Clock;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\LiveKit\CallToken;
use App\Modules\Calls\Support\LiveKit\LiveKitRecorder;
use App\Modules\Calls\Support\LiveKit\Recorder;
use App\Modules\Calls\Support\LiveKit\TrackThere;
use App\Modules\Calls\Support\PieceName;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/*
 * plan-WP-16 decisions 21 to 23: our questions to the recorder and what we make of its answers. The answers have the shape Egress 1.16.0
 * gave (wp08-scratch/p16 and w16b/trial); the group `recorder` asks a real one.
 */

const REC16_PIECE = '019b6e2a-0000-7000-8000-00000000000a';

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->recorder = new LiveKitRecorder(new CallToken(app(Clock::class), 'devkey', 'a-secret-of-thirty-two-letters-xx'), 'http://calls.test:7880');
});

it('is what the container gives for the recorder', function (): void {
    expect(app(Recorder::class))->toBeInstanceOf(LiveKitRecorder::class);
});

it('writes one track into one file as it comes, under the name of our row', function (string $kind, array $media): void {
    Http::fake(['calls.test:7880/twirp/livekit.Egress/StartEgress' => Http::response(['egress_id' => 'EG_1', 'status' => 'EGRESS_STARTING'])]);

    expect($this->recorder->start('room-1', new TrackThere('TR_9', $kind), PieceName::of(REC16_PIECE)))->toBe('EG_1');
    Http::assertSent(fn (Request $request): bool => $request->data() === ['room_name' => 'room-1', 'media' => $media, 'preset' => 'PASSTHROUGH',
        'outputs' => [['file' => ['filepath' => 'pieces/'.REC16_PIECE.'/track', 'disable_manifest' => true]]]]);
})->with(['sound' => ['audio', ['audio' => ['routes' => [['track_id' => 'TR_9']]]]], 'picture' => ['video', ['video_track_id' => 'TR_9']]]);

it('may record, and nothing else', function (): void {
    Http::fake(['*' => Http::response(['egress_id' => 'EG_1'])]);
    $this->recorder->start('room-1', new TrackThere('TR_9', 'audio'), PieceName::of(REC16_PIECE));

    Http::assertSent(function (Request $request): bool {
        $claims = json_decode((string) base64_decode(strtr(explode('.', $request->header('Authorization')[0])[1], '-_', '+/'), true), true);

        return $claims['video'] === ['roomRecord' => true];
    });
});

it('tells "full" from "no answer"', function (): void {
    Http::fake(['*/StartEgress' => Http::sequence()->push(['code' => 'resource_exhausted'], 429)->push(['code' => 'unavailable'], 503)->push(['status' => 'EGRESS_STARTING'])]);
    $refusal = function (): CallServerAway {
        try {
            $this->recorder->start('room-1', new TrackThere('TR_9', 'audio'), PieceName::of(REC16_PIECE));
        } catch (CallServerAway $away) {
            return $away;
        }
        throw new LogicException('it began');
    };

    expect($refusal()->isFull())->toBeTrue()->and($refusal()->isFull())->toBeFalse()->and($refusal()->word)->toBe('');
    Http::swap(new Factory);
    Http::fake(fn () => Http::failedConnection());
    expect($refusal()->word)->toBe('');
});

it('minds nothing when a job has ended already', function (string $word): void {
    Http::fake(['*/StopEgress' => Http::response(['code' => $word], 412)]);
    $this->recorder->stop('EG_1');

    Http::assertSentCount(1);
})->with(['failed_precondition', 'not_found']);

it('reads the jobs of a room: the times of the file, not of the job', function (): void {
    Http::fake(['*/ListEgress' => Http::response(['items' => [
        ['egress_id' => 'EG_1', 'status' => 'EGRESS_ACTIVE', 'started_at' => '1798126820209371238', 'egress' => ['outputs' => [['file' => ['filepath' => 'pieces/'.REC16_PIECE.'/track']]]],
            'file_results' => [['filename' => 'pieces/'.REC16_PIECE.'/track.ogg', 'started_at' => '1798126820914705758', 'ended_at' => '0']]],
        ['egress_id' => 'EG_2', 'egress' => ['outputs' => [['file' => ['filepath' => 'pieces/'.REC16_PIECE.'/track']]]]],
        ['egress_id' => 'EG_3', 'status' => 'EGRESS_FAILED', 'error' => 'Start signal not received', 'file_results' => [['filename' => 'r6/doc/video.mp4', 'started_at' => '1798126820914705758', 'ended_at' => '1798126847818929189']]],
        ['status' => 'EGRESS_ACTIVE'],
    ]])]);

    [$one, $two, $three] = $this->recorder->jobs('room-1');
    expect($one->pieceId)->toBe(REC16_PIECE)->and($one->hasEnded)->toBeFalse()->and($one->startedAt?->format('U.v'))->toBe('1798126820.914')->and($one->endedAt)->toBeNull()
        ->and($one->file)->toBe('pieces/'.REC16_PIECE.'/track.ogg')
        // Just asked: it has no file yet, and the question names our row.
        ->and($two->pieceId)->toBe(REC16_PIECE)->and($two->startedAt)->toBeNull()->and($two->file)->toBeNull()
        ->and($three->pieceId)->toBeNull()->and($three->hasEnded)->toBeTrue()->and($three->problem)->toBe('Start signal not received')->and($three->endedAt?->format('U.v'))->toBe('1798126847.818');
});
