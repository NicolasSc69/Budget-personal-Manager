<?php

namespace App\Repository;

use App\Entity\Account;
use App\Entity\Category;
use App\Entity\Person;
use App\Entity\Transaction;
use App\Enum\Recurrence;
use App\Service\CalculationCache;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Transaction>
 */
class TransactionRepository extends ServiceEntityRepository
{
    /**
     * Sums, counts and balance movements are cached (see CalculationCache) until any entity changes.
     */
    public function __construct(ManagerRegistry $registry, private readonly CalculationCache $calculationCache)
    {
        parent::__construct($registry, Transaction::class);
    }

    /**
     * @return list<string>
     */
    public function findDistinctTitles(): array
    {
        $rows = $this->createQueryBuilder('t')
            ->select('DISTINCT t.title')
            ->andWhere('t.title IS NOT NULL')
            ->andWhere("t.title != ''")
            ->orderBy('t.title', 'ASC')
            ->getQuery()
            ->getScalarResult();

        return array_column($rows, 'title');
    }

    /**
     * Income (sum of positive amounts) and expense (sum of negative amounts, kept negative) of each
     * category's own transactions over the period: a tag holding both is counted on both sides.
     *
     * @return array<int, array{category: Category, incomeTotal: float, expenseTotal: float}>
     */
    public function sumByCategorySince(\DateTimeImmutable $since, ?Account $account = null, ?\DateTimeImmutable $until = null): array
    {
        $qb = $this->getEntityManager()->createQueryBuilder()
            ->select(
                'c AS category',
                'SUM(CASE WHEN t.amount > 0 THEN t.amount ELSE 0 END) AS incomeTotal',
                'SUM(CASE WHEN t.amount < 0 THEN t.amount ELSE 0 END) AS expenseTotal'
            )
            ->from(Category::class, 'c')
            ->join('c.transactions', 't')
            ->andWhere('t.date >= :since')
            ->andWhere('t.date <= :until')
            ->setParameter('since', $since, Types::DATE_IMMUTABLE)
            ->setParameter('until', $until ?? new \DateTimeImmutable('today'), Types::DATE_IMMUTABLE)
            ->groupBy('c.id')
            ->orderBy('c.name', 'ASC');

        if (null !== $account) {
            $qb->andWhere('t.account = :account')->setParameter('account', $account);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * DQL expression of the date a transaction actually impacts the balance (see Transaction::getEffectiveDate()).
     */
    private const EFFECTIVE_DATE = 'COALESCE(t.debitDate, t.date)';

    private const SORTABLE_FIELDS = [
        'title' => 't.title',
        'date' => 't.date',
        'amount' => 't.amount',
        'account' => 'a.label',
        'category' => 'c.name',
        'id' => 't.id',
    ];

    private function buildFilteredQueryBuilder(
        ?Account $account,
        ?Category $category,
        ?\DateTimeImmutable $dateFrom,
        ?\DateTimeImmutable $dateTo,
        ?float $amountMin,
        ?float $amountMax,
        ?string $search = null,
        bool $upcomingOnly = false,
        bool $currentMonthOnly = false,
        bool $excludeForecastExcluded = false,
        bool $byEffectiveDate = false,
        bool $deferredDebitOnly = false,
        bool $chequeOnly = false,
        ?Person $person = null,
    ): \Doctrine\ORM\QueryBuilder {
        $dateExpr = $byEffectiveDate ? self::EFFECTIVE_DATE : 't.date';
        $qb = $this->createQueryBuilder('t')
            ->join('t.account', 'a')
            ->join('t.category', 'c');

        if (null !== $account) {
            $qb->andWhere('t.account = :account')->setParameter('account', $account);
        }

        if (null !== $person) {
            $qb->andWhere('a.person = :person')->setParameter('person', $person);
        }

        if (null !== $category) {
            $qb->andWhere('t.category IN (:categoryIds)')->setParameter('categoryIds', $category->getSelfAndDescendantIds());
        }

        if (null !== $dateFrom) {
            $qb->andWhere($dateExpr.' >= :dateFrom')->setParameter('dateFrom', $dateFrom, Types::DATE_IMMUTABLE);
        }

        if (null !== $dateTo) {
            $qb->andWhere($dateExpr.' <= :dateTo')->setParameter('dateTo', $dateTo, Types::DATE_IMMUTABLE);
        }

        if (null !== $amountMin) {
            $qb->andWhere('t.amount >= :amountMin')->setParameter('amountMin', $amountMin);
        }

        if (null !== $amountMax) {
            $qb->andWhere('t.amount <= :amountMax')->setParameter('amountMax', $amountMax);
        }

        if (null !== $search && '' !== $search) {
            $qb->andWhere('t.title LIKE :search')->setParameter('search', '%'.$search.'%');
        }

        // "Upcoming" means not yet hit the balance: a deferred payment stays upcoming until its
        // debit date, even when the purchase itself is already in the past.
        if ($upcomingOnly) {
            $qb->andWhere(self::EFFECTIVE_DATE.' > :today')->setParameter('today', new \DateTimeImmutable('today'), Types::DATE_IMMUTABLE);
        }

        // Combined with "upcoming", "current month" means "still to hit the balance this month", so it
        // goes by the effective date too: a deferred payment made last month but debited this month counts.
        if ($currentMonthOnly) {
            $monthDateExpr = $upcomingOnly ? self::EFFECTIVE_DATE : $dateExpr;
            $qb->andWhere($monthDateExpr.' >= :monthStart')->setParameter('monthStart', new \DateTimeImmutable('first day of this month'), Types::DATE_IMMUTABLE);
            $qb->andWhere($monthDateExpr.' <= :monthEnd')->setParameter('monthEnd', new \DateTimeImmutable('last day of this month'), Types::DATE_IMMUTABLE);
        }

        if ($deferredDebitOnly) {
            $qb->andWhere('t.isDeferredDebit = true');
        }

        if ($chequeOnly) {
            $qb->andWhere('t.isCheque = true');
        }

        if ($excludeForecastExcluded) {
            $qb->andWhere('c.excludedFromForecast = false');
        }

        return $qb;
    }

    /**
     * @return Transaction[]
     */
    public function findFiltered(
        ?Account $account = null,
        ?Category $category = null,
        ?\DateTimeImmutable $dateFrom = null,
        ?\DateTimeImmutable $dateTo = null,
        ?float $amountMin = null,
        ?float $amountMax = null,
        ?string $search = null,
        string $sortField = 'date',
        string $sortDirection = 'desc',
        ?int $limit = null,
        ?int $offset = null,
        bool $upcomingOnly = false,
        bool $currentMonthOnly = false,
        bool $deferredDebitOnly = false,
        bool $chequeOnly = false,
        ?Person $person = null,
    ): array {
        $qb = $this->buildFilteredQueryBuilder($account, $category, $dateFrom, $dateTo, $amountMin, $amountMax, $search, $upcomingOnly, $currentMonthOnly, deferredDebitOnly: $deferredDebitOnly, chequeOnly: $chequeOnly, person: $person);

        $sortExpr = self::SORTABLE_FIELDS[$sortField] ?? self::SORTABLE_FIELDS['date'];
        $direction = 'asc' === strtolower($sortDirection) ? 'ASC' : 'DESC';

        $qb->orderBy($sortExpr, $direction);
        if ('t.date' !== $sortExpr) {
            $qb->addOrderBy('t.date', 'DESC');
        }
        $qb->addOrderBy('t.id', 'DESC');

        if (null !== $limit) {
            $qb->setMaxResults($limit);
        }

        if (null !== $offset) {
            $qb->setFirstResult($offset);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Sorted by tag, then alphabetically by title, then by date — used by the PDF export, which always
     * groups by tag as a report structure regardless of whatever column sort is active on screen.
     *
     * @return Transaction[]
     */
    public function findFilteredForExport(
        ?Account $account = null,
        ?Category $category = null,
        ?\DateTimeImmutable $dateFrom = null,
        ?\DateTimeImmutable $dateTo = null,
        ?float $amountMin = null,
        ?float $amountMax = null,
        ?string $search = null,
        bool $upcomingOnly = false,
        bool $currentMonthOnly = false,
        bool $deferredDebitOnly = false,
        bool $chequeOnly = false,
        ?Person $person = null,
    ): array {
        $qb = $this->buildFilteredQueryBuilder($account, $category, $dateFrom, $dateTo, $amountMin, $amountMax, $search, $upcomingOnly, $currentMonthOnly, deferredDebitOnly: $deferredDebitOnly, chequeOnly: $chequeOnly, person: $person);

        $qb->orderBy('c.name', 'ASC')
            ->addOrderBy('t.title', 'ASC')
            ->addOrderBy('t.date', 'ASC')
            ->addOrderBy('t.id', 'ASC');

        return $qb->getQuery()->getResult();
    }

    public function countFiltered(
        ?Account $account = null,
        ?Category $category = null,
        ?\DateTimeImmutable $dateFrom = null,
        ?\DateTimeImmutable $dateTo = null,
        ?float $amountMin = null,
        ?float $amountMax = null,
        ?string $search = null,
        bool $upcomingOnly = false,
        bool $currentMonthOnly = false,
        bool $deferredDebitOnly = false,
        bool $chequeOnly = false,
        ?Person $person = null,
    ): int {
        return $this->calculationCache->get(__METHOD__, [CalculationCache::TRANSACTION, CalculationCache::ACCOUNT, CalculationCache::CATEGORY, CalculationCache::PERSON], get_defined_vars(), function () use ($account, $category, $dateFrom, $dateTo, $amountMin, $amountMax, $search, $upcomingOnly, $currentMonthOnly, $deferredDebitOnly, $chequeOnly, $person): int {
            $qb = $this->buildFilteredQueryBuilder($account, $category, $dateFrom, $dateTo, $amountMin, $amountMax, $search, $upcomingOnly, $currentMonthOnly, deferredDebitOnly: $deferredDebitOnly, chequeOnly: $chequeOnly, person: $person);

            return (int) $qb->select('COUNT(t.id)')->getQuery()->getSingleScalarResult();
        });
    }

    public function sumFiltered(
        ?Account $account = null,
        ?Category $category = null,
        ?\DateTimeImmutable $dateFrom = null,
        ?\DateTimeImmutable $dateTo = null,
        ?float $amountMin = null,
        ?float $amountMax = null,
        ?string $search = null,
        bool $upcomingOnly = false,
        bool $currentMonthOnly = false,
        bool $excludeForecastExcluded = false,
        bool $byEffectiveDate = false,
        bool $deferredDebitOnly = false,
        bool $chequeOnly = false,
        ?Person $person = null,
    ): float {
        return $this->calculationCache->get(__METHOD__, [CalculationCache::TRANSACTION, CalculationCache::ACCOUNT, CalculationCache::CATEGORY, CalculationCache::PERSON], get_defined_vars(), function () use ($account, $category, $dateFrom, $dateTo, $amountMin, $amountMax, $search, $upcomingOnly, $currentMonthOnly, $excludeForecastExcluded, $byEffectiveDate, $deferredDebitOnly, $chequeOnly, $person): float {
            $qb = $this->buildFilteredQueryBuilder($account, $category, $dateFrom, $dateTo, $amountMin, $amountMax, $search, $upcomingOnly, $currentMonthOnly, $excludeForecastExcluded, $byEffectiveDate, $deferredDebitOnly, $chequeOnly, $person);

            $total = $qb->select('SUM(t.amount)')->getQuery()->getSingleScalarResult();

            return null !== $total ? (float) $total : 0.0;
        });
    }

    /**
     * @return Transaction[]
     */
    public function findRecent(?Account $account = null, int $limit = 10): array
    {
        // Transaction has no createdAt column, so the auto-increment id (which only ever
        // grows) is the reliable proxy for insertion order; t.date is a business date that
        // can be set in the past or future and doesn't reflect when a row was created.
        $qb = $this->createQueryBuilder('t')
            ->orderBy('t.id', 'DESC')
            ->setMaxResults($limit);

        if (null !== $account) {
            $qb->andWhere('t.account = :account')->setParameter('account', $account);
        }

        return $qb->getQuery()->getResult();
    }

    /**
     * Lightweight list of the balance movements (no entity hydration, which is by far the slowest
     * part on large histories): effective date ('Y-m-d', see Transaction::getEffectiveDate()),
     * amount and category id, ordered by effective date then id.
     *
     * @return list<array{date: string, amount: float, categoryId: ?int}>
     */
    public function findBalanceMovements(?Account $account = null): array
    {
        return $this->calculationCache->get(__METHOD__, [CalculationCache::TRANSACTION, CalculationCache::ACCOUNT], ['account' => $account], function () use ($account) {
            $qb = $this->createQueryBuilder('t')
                ->select(self::EFFECTIVE_DATE.' AS effectiveDate', 't.amount AS amount', 'IDENTITY(t.category) AS categoryId')
                ->orderBy('effectiveDate', 'ASC')
                ->addOrderBy('t.id', 'ASC');

            if (null !== $account) {
                $qb->andWhere('t.account = :account')->setParameter('account', $account);
            }

            return array_map(static fn (array $row): array => [
                'date' => substr((string) $row['effectiveDate'], 0, 10),
                'amount' => (float) $row['amount'],
                'categoryId' => null !== $row['categoryId'] ? (int) $row['categoryId'] : null,
            ], $qb->getQuery()->getScalarResult());
        });
    }

    public function findEarliestDate(?Account $account = null): ?\DateTimeImmutable
    {
        return $this->calculationCache->get(__METHOD__, [CalculationCache::TRANSACTION, CalculationCache::ACCOUNT], ['account' => $account], function () use ($account) {
            return $this->findAggregateDate('MIN('.self::EFFECTIVE_DATE.')', $account);
        });
    }

    public function findLatestDate(?Account $account = null): ?\DateTimeImmutable
    {
        return $this->calculationCache->get(__METHOD__, [CalculationCache::TRANSACTION, CalculationCache::ACCOUNT], ['account' => $account], function () use ($account) {
            return $this->findAggregateDate('MAX('.self::EFFECTIVE_DATE.')', $account);
        });
    }

    private function findAggregateDate(string $select, ?Account $account): ?\DateTimeImmutable
    {
        $qb = $this->createQueryBuilder('t')
            ->select($select);

        if (null !== $account) {
            $qb->andWhere('t.account = :account')->setParameter('account', $account);
        }

        $result = $qb->getQuery()->getSingleScalarResult();

        return null !== $result ? new \DateTimeImmutable($result) : null;
    }

    public function sumAll(?Account $account = null): float
    {
        return $this->calculationCache->get(__METHOD__, [CalculationCache::TRANSACTION, CalculationCache::ACCOUNT], ['account' => $account], function () use ($account) {
            $qb = $this->createQueryBuilder('t')
                ->select('SUM(t.amount)');

            if (null !== $account) {
                $qb->andWhere('t.account = :account')->setParameter('account', $account);
            }

            $total = $qb->getQuery()->getSingleScalarResult();

            return ($total !== null ? (float) $total : 0.0) + $this->getInitialBalanceOffset($account);
        });
    }

    public function sumUntil(\DateTimeImmutable $until, ?Account $account = null): float
    {
        return $this->calculationCache->get(__METHOD__, [CalculationCache::TRANSACTION, CalculationCache::ACCOUNT], ['until' => $until, 'account' => $account], function () use ($until, $account) {
            $qb = $this->createQueryBuilder('t')
                ->select('SUM(t.amount)')
                ->andWhere(self::EFFECTIVE_DATE.' <= :until')
                ->setParameter('until', $until, Types::DATE_IMMUTABLE);

            if (null !== $account) {
                $qb->andWhere('t.account = :account')->setParameter('account', $account);
            }

            $total = $qb->getQuery()->getSingleScalarResult();

            return ($total !== null ? (float) $total : 0.0) + $this->getInitialBalanceOffset($account);
        });
    }

    /**
     * Solde de départ à ajouter aux sommes de transactions : celui du compte donné,
     * ou la somme des soldes initiaux de tous les comptes si aucun compte n'est précisé.
     */
    public function getInitialBalanceOffset(?Account $account = null): float
    {
        if (null !== $account) {
            return null !== $account->getInitialBalance() ? (float) $account->getInitialBalance() : 0.0;
        }

        $total = $this->getEntityManager()->createQueryBuilder()
            ->select('SUM(a.initialBalance)')
            ->from(Account::class, 'a')
            ->getQuery()
            ->getSingleScalarResult();

        return $total !== null ? (float) $total : 0.0;
    }

    /**
     * @return Transaction[]
     */
    public function findRecurringTemplates(?Account $account = null, ?Recurrence $recurrence = null): array
    {
        $qb = $this->createQueryBuilder('t')
            ->andWhere('t.recurrence != :none')
            ->andWhere('t.recurrenceParent IS NULL')
            ->setParameter('none', Recurrence::NONE);

        if (null !== $account) {
            $qb->andWhere('t.account = :account')->setParameter('account', $account);
        }

        if (null !== $recurrence) {
            $qb->andWhere('t.recurrence = :recurrence')->setParameter('recurrence', $recurrence);
        }

        return $qb->getQuery()->getResult();
    }

    public function findLastOccurrenceDate(Transaction $template): \DateTimeImmutable
    {
        $lastChildDate = $this->createQueryBuilder('t')
            ->select('MAX(t.date)')
            ->andWhere('t.recurrenceParent = :template')
            ->setParameter('template', $template)
            ->getQuery()
            ->getSingleScalarResult();

        if (null === $lastChildDate) {
            return $template->getDate();
        }

        $lastChildDate = new \DateTimeImmutable($lastChildDate);

        return $lastChildDate > $template->getDate() ? $lastChildDate : $template->getDate();
    }

    public function existsOccurrenceBetween(Transaction $template, \DateTimeImmutable $start, \DateTimeImmutable $end): bool
    {
        $count = $this->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.date >= :start')
            ->andWhere('t.date < :end')
            ->andWhere('t.id = :templateId OR t.recurrenceParent = :template')
            ->setParameter('start', $start, Types::DATE_IMMUTABLE)
            ->setParameter('end', $end, Types::DATE_IMMUTABLE)
            ->setParameter('templateId', $template->getId())
            ->setParameter('template', $template)
            ->getQuery()
            ->getSingleScalarResult();

        return $count > 0;
    }

    /**
     * Recurring transactions (series templates and their occurrences) dated on a Sunday,
     * oldest first.
     *
     * @return list<Transaction>
     */
    public function findRecurringOnSunday(?Account $account = null): array
    {
        $ids = $this->findRecurringOnSundayIds($account);
        if ([] === $ids) {
            return [];
        }

        return $this->createQueryBuilder('t')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('t.date', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countRecurringOnSunday(?Account $account = null): int
    {
        return $this->calculationCache->get(__METHOD__, [CalculationCache::TRANSACTION, CalculationCache::ACCOUNT], ['account' => $account], function () use ($account) {
            return count($this->findRecurringOnSundayIds($account));
        });
    }

    /**
     * Ids of the recurring transactions dated on a Sunday. Only the id and date are fetched (no
     * entity hydration) and the day-of-week filter is applied in PHP since DQL has no portable
     * day-of-week function: recurring series accumulate many occurrences over time, so loading
     * them all as entities just to count the Sunday ones was slow.
     *
     * @return list<int>
     */
    private function findRecurringOnSundayIds(?Account $account): array
    {
        $qb = $this->createQueryBuilder('t')
            ->select('t.id AS id', 't.date AS date')
            ->andWhere('t.recurrence != :none OR t.recurrenceParent IS NOT NULL')
            ->setParameter('none', Recurrence::NONE);

        if (null !== $account) {
            $qb->andWhere('t.account = :account')->setParameter('account', $account);
        }

        $ids = [];
        foreach ($qb->getQuery()->getArrayResult() as $row) {
            $date = $row['date'] instanceof \DateTimeInterface ? $row['date'] : new \DateTimeImmutable((string) $row['date']);
            if ('7' === $date->format('N')) {
                $ids[] = (int) $row['id'];
            }
        }

        return $ids;
    }
}
