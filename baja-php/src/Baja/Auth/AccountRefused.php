<?php
declare(strict_types=1);

namespace Baja\Auth;

/**
 * A name that cannot become a user here, or not by itself (UserAccounts).
 * Nothing was written. The message is in Portuguese and fit to show to whoever
 * typed the name.
 */
final class AccountRefused extends \InvalidArgumentException
{
}
