<?php
namespace Frappant\FrpFormAnswers\Domain\Repository;

use Frappant\FrpFormAnswers\Database\QueryGenerator;
use Frappant\FrpFormAnswers\Domain\Model\FormEntryDemand;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Extbase\Persistence\Exception\IllegalObjectTypeException;
use TYPO3\CMS\Extbase\Persistence\Generic\PersistenceManager;
use TYPO3\CMS\Extbase\Persistence\Generic\QueryResult;
use TYPO3\CMS\Extbase\Persistence\Generic\Typo3QuerySettings;
use TYPO3\CMS\Extbase\Persistence\QueryInterface;
use Frappant\FrpFormAnswers\Utility\BackendUtility;

/***
 *
 * This file is part of the "Form Answer Saver" Extension for TYPO3 CMS.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with this source code.
 *
 *  (c) 2017 !frappant <support@frappant.ch>
 *
 ***/

/**
 * The repository for FormEntries
 */
class FormEntryRepository extends \TYPO3\CMS\Extbase\Persistence\Repository
{
    /**
     * Finds all FormEntries given by conf Array
     * @param  \Frappant\FrpFormAnswers\Domain\Model\FormEntryDemand $formEntryDemand
     * @return QueryResult
     */
    public function findByDemand(FormEntryDemand $formEntryDemand, int $pid = 0)
    {

        $query = $this->createQuery();
        $pids = $this->resolveDemandedPids($formEntryDemand, $pid);

        if ($pids === null) {
            $query->getQuerySettings()->setRespectStoragePage(false);
        } else {
            $query->getQuerySettings()->setRespectStoragePage(true);
            // Extbase does not accept an empty list. No page has the uid -1,
            // so a demand without any page matches nothing.
            $query->getQuerySettings()->setStoragePageIds($pids !== [] ? $pids : [-1]);
        }


        $constraints = [];

        if (!$formEntryDemand->getSelectAll()) {
            $constraints[] = $query->equals('exported', false);
        }

        if ($formEntryDemand->getForm()) {
            $constraints[] = $query->equals('fieldHash', $formEntryDemand->getForm());
        }

        if ($formEntryDemand->getFormName()) {
            $constraints[] = $query->equals('form', $formEntryDemand->getFormName());
        }

        if (count($constraints)) {
            $query->matching($query->logicalAnd(...$constraints));
        }
        return $query->execute();
    }

    /**
     * The pages a demand covers, null for every page there is.
     *
     * @return int[]|null
     */
    private function resolveDemandedPids(FormEntryDemand $formEntryDemand, int $pid): ?array
    {
        $accessiblePids = $formEntryDemand->getAccessiblePids();

        if ($formEntryDemand->getAllPids()) {
            return $accessiblePids;
        }

        if ($accessiblePids !== null && !in_array($pid, $accessiblePids, true)) {
            return [];
        }

        return [$pid];
    }

    /**
     * The pages with entries that the current backend user may access, null if
     * the user is not restricted.
     *
     * @return int[]|null
     */
    public function findAccessiblePidsWithEntries(): ?array
    {
        if (BackendUtility::isBackendAdmin()) {
            return null;
        }

        $table = 'tx_frpformanswers_domain_model_formentry';
        $pids = GeneralUtility::makeInstance(ConnectionPool::class)->getQueryBuilderForTable($table)
            ->select('pid')
            ->from($table)
            ->groupBy('pid')
            ->executeQuery()
            ->fetchFirstColumn();

        return BackendUtility::filterPagesForAccess($pids);
    }

    /**
     * Find all within a Page and all subpages
     *
     * @param int $pid start page identifier
     * @return QueryResult
     */
    public function findAllInPidAndRootline($pid)
    {
        $query = $this->createQuery();
        $query->getQuerySettings()->setRespectStoragePage(false);

        $queryGenerator = GeneralUtility::makeInstance(QueryGenerator::class);
        $pids = GeneralUtility::trimExplode(',', $queryGenerator->getTreeList($pid, 20, 0, 1), true);

        if (!BackendUtility::isBackendAdmin()) {
            $pids = BackendUtility::filterPagesForAccess($pids);
        }

        // No accessible page means no entry, not every entry. No page has the
        // uid -1, and Extbase does not accept an empty list.
        $query->matching($query->in('pid', $pids !== [] ? $pids : [-1]));

        $query->setOrderings(['pid' => QueryInterface::ORDER_ASCENDING]);

        return $query->execute();
    }

    /**
     * Finds the last Form Entry of a given yaml File (form) - used to set the submitUid in SaveFormToDatabaseFinisher
     *
     * @param String $form
     * @return QueryResult
     */
    public function getLastFormAnswerByIdentifyer($form)
    {
        $query = $this->createQuery();
        $query->getQuerySettings()->setRespectStoragePage(false);
        $query->setOrderings(
            array(
                'submitUid' => \TYPO3\CMS\Extbase\Persistence\QueryInterface::ORDER_DESCENDING
            )
        );

        $query->matching($query->equals('form', $form));
        $query->setLimit(1);

        return $query->execute()->getFirst();
    }

    public function setFormsToExported($forms)
    {
        foreach ($forms as $entry) {
            $entry->setExported(true);
            $this->update($entry);
        }

        $persistenceManager = GeneralUtility::makeInstance(PersistenceManager::class);

        $persistenceManager->persistAll();
    }
}
