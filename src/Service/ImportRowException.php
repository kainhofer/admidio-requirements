<?php
namespace AdmidioPlugin\Requirements\Service;

use InvalidArgumentException;

/**
 * A row of an import that names its member in a way the import cannot resolve, with what the
 * import page needs to group the row with others of the same problem and to suggest a fix.
 *
 * The message stays the sentence the command line prints. The kind and the details are what the
 * page reads: which name was not found and who might have been meant, which members share a name,
 * or which member each column of the row named.
 *
 * @copyright Reinhold Kainhofer
 * @see https://www.admidio.org/
 * @license https://www.gnu.org/licenses/gpl-2.0.html GNU General Public License v2.0 only
 */
class ImportRowException extends InvalidArgumentException
{
    /** No member has the name the row gives. */
    public const MEMBER_NOT_FOUND = 'member_not_found';
    /** Several members have the name or the profile value the row gives. */
    public const MEMBER_AMBIGUOUS = 'member_ambiguous';
    /** The member columns of the row name different members. */
    public const MEMBER_CONFLICT = 'member_conflict';

    private string $kind;
    /** @var array<string,mixed> */
    private array $details;

    /**
     * @param string $message the sentence that describes the problem, as the command line prints it
     * @param string $kind one of the MEMBER_* constants
     * @param array<string,mixed> $details what the page shows for this kind: the name or value the row
     *     gives, and the members it found or that might have been meant
     */
    public function __construct(string $message, string $kind, array $details)
    {
        parent::__construct($message);
        $this->kind = $kind;
        $this->details = $details;
    }

    /**
     * The kind of problem, one of the MEMBER_* constants.
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * What the page shows for the problem.
     *
     * @return array<string,mixed>
     */
    public function getDetails(): array
    {
        return $this->details;
    }
}
