<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Contact;

use App\Models\User;
use App\Modules\Support\Actions\Alarm\SeeAlarm;
use App\Modules\Support\Models\ContactMessage;
use App\Modules\Support\Support\ContactReaders;
use App\Modules\Support\Support\SupportProblem;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** One message of the contact page for one of ours, asked again at that moment. Every no is the 404 of an id that does not exist. */
final class ContactDesk
{
    public const array IN_WORK = ['open', 'in_progress'];

    public function __construct(private readonly ContactReaders $readers) {}

    public function find(User $staff, string $id): ContactMessage
    {
        return $this->readers->readable($staff)->whereKey($id)->first() ?? throw new NotFoundHttpException;
    }

    /**
     * Inside the transaction of the caller: locked first, asked after. It is still in work.
     *
     * @throws SupportProblem
     */
    public function lock(User $staff, string $id): ContactMessage
    {
        $message = ContactMessage::query()->whereKey($id)->lockForUpdate()->first();
        if ($message === null || ! $this->readers->readable($staff)->whereKey($id)->exists()) {
            throw new NotFoundHttpException;
        }
        if (! in_array($message->status, self::IN_WORK, true)) {
            throw new SupportProblem('contact_ended');
        }

        return $message;
    }

    /**
     * To end it: whoever has taken it, and not while a danger word waits to be looked at.
     *
     * @throws SupportProblem
     */
    public function toEnd(User $staff, string $id): ContactMessage
    {
        $message = $this->lock($staff, $id);
        if ($message->assigned_to !== $staff->id) {
            throw new SupportProblem('take_first');
        }
        if (SeeAlarm::stateOf($message) !== null) {
            throw new SupportProblem('contact_see_first');
        }

        return $message;
    }
}
