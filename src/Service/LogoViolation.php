<?php

namespace App\Service;

/**
 * The rule violations of a logo upload, shown at the logo field of the settings form.
 */
final class LogoViolation
{
    /** The file is not an image that can be processed (e.g. a truncated PNG, an SVG that is not well-formed) */
    public static function unreadable(): DomainRuleViolation
    {
        return new DomainRuleViolation('logo_unreadable', 'settings.logo.unreadable', propertyPath: 'logoFile');
    }

    /** The SVG cannot be stored safely and completely (unsafe styles, or nothing visible left after cleaning) */
    public static function unsupportedSvg(): DomainRuleViolation
    {
        return new DomainRuleViolation('logo_svg_unsupported', 'settings.logo.svg_unsupported', propertyPath: 'logoFile');
    }
}
