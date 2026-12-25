<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

use JeffersonGoncalves\HelpDesk\Models\EmailChannel;

class ChannelResolver
{
    /**
     * The channel an email belongs to: the one with the highest priority among
     * those whose address it names.
     *
     * @param  list<string>  $addresses  as AddressList::parse() returns them
     */
    public function resolve(array $addresses, ?string $driver = null): ?EmailChannel
    {
        if ($addresses === []) {
            return null;
        }

        return EmailChannel::query()
            ->when($driver !== null, fn ($query) => $query->where('driver', $driver))
            ->orderByDesc('priority')
            ->orderBy('id')
            ->get()
            ->first(fn (EmailChannel $channel): bool => in_array(mb_strtolower(trim($channel->email_address)), $addresses, true));
    }
}
