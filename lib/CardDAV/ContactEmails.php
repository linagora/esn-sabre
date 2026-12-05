<?php

namespace ESN\CardDAV;

use Sabre\VObject\Component\VCard;

/**
 * Every email of a contact, as stored in the 'emails' field of its card to find it by any of them. The values keep
 * their case: CONTACT_SORT_COLLATION makes the lookup ignore it, as for the email sort.
 */
final class ContactEmails
{
    const FIELD = 'emails';

    /**
     * The email values of the card, normalized and without duplicates, empty ones left out.
     */
    public static function of(VCard $vcard): array
    {
        $emails = [];
        foreach ($vcard->select('EMAIL') as $email) {
            $emails[] = self::normalize((string)$email);
        }

        return array_values(array_unique(array_filter($emails, fn($email) => $email !== '')));
    }

    /**
     * The MongoDB condition matching the cards holding the email, to run with CONTACT_SORT_COLLATION. A card stored
     * without the field (before migration 8, or by a replica still running the older code) is matched on its
     * preferred email, stored with or without `mailto:`.
     */
    public static function condition(string $email): array
    {
        $email = self::normalize($email);

        return [ '$or' => [
            [ self::FIELD => $email ],
            [ self::FIELD => [ '$exists' => false ], 'email_sort' => [ '$in' => [ $email, 'mailto:' . $email ] ] ]
        ] ];
    }

    /**
     * An email as stored and looked up: trimmed, without a leading `mailto:` in any case.
     */
    public static function normalize(string $email): string
    {
        return trim(preg_replace('/^mailto:/i', '', trim($email)));
    }
}
