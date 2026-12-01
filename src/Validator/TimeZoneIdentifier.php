<?php

namespace App\Validator;

use Attribute;
use Symfony\Component\Validator\Constraint;

/**
 * A time zone identifier known to PHP — also a legacy alias such as Europe/Kiev — but no offset or abbreviation.
 * Unlike Assert\Timezone this does not depend on DateTimeZone::listIdentifiers(), whose legacy entries differ between
 * PHP builds: a zone a user chose stays valid after a tzdata update turns it into an alias.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class TimeZoneIdentifier extends Constraint
{
    public string $message = 'user.time_zone.invalid';
}
