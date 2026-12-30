<?php

declare(strict_types=1);

namespace App\Modules\Support\Support;

use App\Models\User;
use App\Modules\Support\Models\ContactMessage;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who of ours reads a message of the contact page (plan-WP-15 decision 32). We cannot know whom a complaint there is about, so only the
 * admins and the medical lead read one, and whatever was handed to them; operations see that it waits. The medical lead sees nothing
 * else here. Whoever has the number of the writer never sees it on this side.
 */
final class ContactReaders
{
    public function __construct(private readonly ComplaintReaders $readers) {}

    /** @return Builder<ContactMessage> what stands in the list of this login, also without its words */
    public function listed(User $staff): Builder
    {
        return $this->of($staff, false);
    }

    /** @return Builder<ContactMessage> what this login may open and work on */
    public function readable(User $staff): Builder
    {
        return $this->of($staff, true);
    }

    public function isLead(User $staff): bool
    {
        return $this->readers->holds($staff, 'ADM', 'ML');
    }

    public function isAdmin(User $staff): bool
    {
        return $this->readers->holds($staff, 'ADM');
    }

    public static function isPrivate(ContactMessage $message): bool
    {
        return $message->topic === 'complaint' || $message->handed_over_at !== null;
    }

    /** @return list<User> who is told of one that operations may not read */
    public static function leads(ContactMessage $message, string ...$roles): array
    {
        $staff = StaffWho::hold(...($roles === [] ? ['ADM', 'ML'] : $roles));
        if ($message->phone_hash === null) {
            return $staff;
        }
        $same = ContactMessage::query()->whereKey($message->id)->join('users', 'users.phone_hash', '=', 'contact_messages.phone_hash')->pluck('users.id')->all();

        return array_values(array_filter($staff, fn (User $one): bool => ! in_array($one->id, $same, true)));
    }

    /** @return Builder<ContactMessage> */
    private function of(User $staff, bool $words): Builder
    {
        $messages = ContactMessage::query()->whereRaw('NOT EXISTS (SELECT 1 FROM users me WHERE me.id = ? AND me.phone_hash = contact_messages.phone_hash)', [$staff->id]);
        $private = fn (Builder $any): Builder => $any->where('topic', 'complaint')->orWhereNotNull('handed_over_at');

        return match (true) {
            $this->isAdmin($staff) => $messages,
            $staff->can(SupportPermissions::CHAT_ANSWER) => $words ? $messages->whereNot($private) : $messages,
            $this->isLead($staff) => $messages->where($private),
            default => $messages->whereRaw('false'),
        };
    }
}
