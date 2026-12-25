<?php

namespace JeffersonGoncalves\HelpDesk\Mail;

use JeffersonGoncalves\HelpDesk\Models\EmailChannel;

class ChannelResolver
{
    /**
     * The channel an email belongs to: the one with the highest priority among
     * those whose address, or one of its aliases, it names.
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
            ->first(fn (EmailChannel $channel): bool => array_intersect($channel->addresses(), $addresses) !== []);
    }
}
