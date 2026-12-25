<?php

namespace JeffersonGoncalves\HelpDesk\Services;

use JeffersonGoncalves\HelpDesk\Mail\MailKey;
use JeffersonGoncalves\HelpDesk\Models\InboundEmail;
use JeffersonGoncalves\HelpDesk\Models\InboundMail;

/**
 * Ties the copies of one email together.
 */
class InboundMailRegistry
{
    /**
     * The email this arrival is a copy of, locked until the surrounding
     * transaction ends. Null when that cannot be told: it then stands alone.
     */
    public function claim(InboundEmail $arrival): ?InboundMail
    {
        $key = MailKey::for($arrival);

        if ($key === null) {
            return null;
        }

        $mail = $this->lock($key);

        // The same content twice at one address was sent twice.
        if ($this->arrivedAtSameAddress($mail, $arrival)) {
            $key = hash('sha256', $key.'|'.$arrival->provider_id);
            $mail = $this->lock($key);
        }

        $arrival->update(['mail_key' => $key, 'inbound_mail_id' => $mail->id]);

        return $mail;
    }

    protected function lock(string $key): InboundMail
    {
        InboundMail::createOrFirst(['mail_key' => $key]);

        return InboundMail::where('mail_key', $key)->lockForUpdate()->firstOrFail();
    }

    protected function arrivedAtSameAddress(InboundMail $mail, InboundEmail $arrival): bool
    {
        $address = $arrival->arrivedAt();

        return $mail->arrivals()
            ->whereKeyNot($arrival->id)
            ->whereNull('erased_at')
            ->get()
            ->contains(fn (InboundEmail $other): bool => $address === [] || $other->arrivedAt() === $address);
    }
}
