<?php

namespace App\Entity;

use App\Repository\UserRepository;
use App\Validator\TimeZoneIdentifier;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\DBAL\Types\Types;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\UniqueConstraint(name: 'UNIQ_IDENTIFIER_EMAIL', fields: ['email'])]
#[UniqueEntity(fields: ['email'], message: 'user.email_taken')]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    /** Limit of the opening overtime balance: 10,000 hours either way */
    public const int MAX_OPENING_BALANCE_MINUTES = 600_000;

    /** Plausible balance start dates (a typo like 0202 would make every balance walk through centuries) */
    public const string MIN_BALANCE_START_DATE = '1970-01-01';
    public const string MAX_BALANCE_START_DATE = '2999-12-31';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    #[Assert\NotBlank]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    private ?string $email = null;

    /**
     * @var list<string> The user roles
     */
    #[ORM\Column]
    private array $roles = [];

    #[ORM\Column(length: 120)]
    #[Assert\Length(max: 120)]
    private string $name = '';

    #[ORM\Column(type: Types::INTEGER)]
    #[Assert\NotNull]
    #[Assert\Range(min: 0, max: 24*60, notInRangeMessage: 'user.daily_work_minutes.range')]
    private int $dailyWorkMinutes = 0;

    /** Personal time zone (IANA identifier); null = the organisation's default (APP_TIMEZONE), see UserTimeZone */
    #[ORM\Column(length: 64, nullable: true)]
    #[TimeZoneIdentifier]
    private ?string $timeZone = null;

    /**
     * First day with target time and of the overtime balance, e.g. the first working day. No target time before it,
     * also in earlier years. Without carry-over (setting) the balance of its year starts there with 0; with carry-over
     * it runs on from there with the opening balance. Null: target time without a limit; the balance starts on
     * 1 January, with carry-over on the day of the first time entry, at the latest today (target time still counts
     * before that day — only a set date cuts it).
     */
    #[ORM\Column(type: Types::DATE_IMMUTABLE, nullable: true)]
    #[Assert\Range(min: self::MIN_BALANCE_START_DATE, max: self::MAX_BALANCE_START_DATE, notInRangeMessage: 'user.balance_start_date.range')]
    private ?\DateTimeImmutable $balanceStartDate = null;

    /** Overtime balance at the start of the balance start day, e.g. taken over from a previous system (negative = deficit) */
    #[ORM\Column(type: Types::INTEGER, options: ['default' => 0])]
    #[Assert\Range(min: -self::MAX_OPENING_BALANCE_MINUTES, max: self::MAX_OPENING_BALANCE_MINUTES, notInRangeMessage: 'user.opening_balance.range')]
    private int $openingBalanceMinutes = 0;

    /**
     * @var string The hashed password
     */
    #[ORM\Column]
    private ?string $password = null;

    /**
     * @var Collection<int, TimeEntry>
     */
    #[ORM\OneToMany(targetEntity: TimeEntry::class, mappedBy: 'user')]
    private Collection $timeEntries;

    #[ORM\ManyToMany(targetEntity: Holiday::class, mappedBy: 'users')]
    private Collection $holidays;

    public function __construct()
    {
        $this->timeEntries = new ArrayCollection();
        $this->holidays = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * A visual identifier that represents this user.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        return (string) $this->email;
    }

    /**
     * @see UserInterface
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // guarantee every user at least has ROLE_USER
        $roles[] = 'ROLE_USER';

        return array_unique($roles);
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function getDailyWorkMinutes(): int
    {
        return $this->dailyWorkMinutes;
    }

    public function setDailyWorkMinutes(int $dailyWorkMinutes): void
    {
        $this->dailyWorkMinutes = $dailyWorkMinutes;
    }

    public function getTimeZone(): ?string
    {
        return $this->timeZone;
    }

    public function setTimeZone(?string $timeZone): void
    {
        $this->timeZone = $timeZone === '' ? null : $timeZone;
    }

    public function getBalanceStartDate(): ?\DateTimeImmutable
    {
        return $this->balanceStartDate;
    }

    public function setBalanceStartDate(?\DateTimeImmutable $balanceStartDate): void
    {
        $this->balanceStartDate = $balanceStartDate;
    }

    public function getOpeningBalanceMinutes(): int
    {
        return $this->openingBalanceMinutes;
    }

    public function setOpeningBalanceMinutes(int $openingBalanceMinutes): void
    {
        $this->openingBalanceMinutes = $openingBalanceMinutes;
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): ?string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    /**
     * Ensure the session doesn't contain actual password hashes by CRC32C-hashing them, as supported since Symfony 7.3.
     */
    public function __serialize(): array
    {
        $data = (array) $this;
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password);

        return $data;
    }

    /**
     * @return Collection<int, TimeEntry>
     */
    public function getTimeEntries(): Collection
    {
        return $this->timeEntries;
    }

    public function addTimeEntry(TimeEntry $timeEntry): static
    {
        if (!$this->timeEntries->contains($timeEntry)) {
            $this->timeEntries->add($timeEntry);
            $timeEntry->setUser($this);
        }

        return $this;
    }

    public function removeTimeEntry(TimeEntry $timeEntry): static
    {
        if ($this->timeEntries->removeElement($timeEntry)) {
            // set the owning side to null (unless already changed)
            if ($timeEntry->getUser() === $this) {
                $timeEntry->setUser(null);
            }
        }

        return $this;
    }

    public function getHolidays(): Collection
    {
        return $this->holidays;
    }
}
