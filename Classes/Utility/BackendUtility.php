<?php
namespace Frappant\FrpFormAnswers\Utility;

use TYPO3\CMS\Core\Authentication\BackendUserAuthentication;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\CMS\Backend\Utility\BackendUtility as BackendUtilityCore;
use TYPO3\CMS\Core\Context\Context;

/**
 * Class BackendUtility
 */
class BackendUtility extends BackendUtilityCore
{

    /**
     * Check if backend user is admin
     *
     * @return bool
     */
    public static function isBackendAdmin()
    {
        return ($GLOBALS['BE_USER'] ?? null) instanceof BackendUserAuthentication && $GLOBALS['BE_USER']->isAdmin();
    }

    /**
     * Filter a pid array with only the pages that are allowed to be viewed from the backend user.
     * If the backend user is an admin, show all of course - so ignore this filter.
     *
     * @param array $pids
     * @return array
     */
    public static function filterPagesForAccess(array $pids)
    {
        $pids = array_map('intval', $pids);

        if (self::isBackendAdmin()) {
            return $pids;
        }

        $backendUser = $GLOBALS['BE_USER'] ?? null;
        if (!$backendUser instanceof BackendUserAuthentication) {
            return [];
        }

        return array_values(array_filter($pids, static function (int $pid) use ($backendUser): bool {
            $page = $pid > 0 ? self::getRecord('pages', $pid) : null;

            return is_array($page)
                && $backendUser->isInWebMount($pid)
                && $backendUser->doesUserHaveAccess($page, 1);
        }));
    }

    /**
     * Whether the current backend user may access the given page. The root
     * level is no page, so only admins have access to it.
     */
    public static function isPageAccessible(int $pid): bool
    {
        return self::filterPagesForAccess([$pid]) !== [];
    }

    /**
     * @return BackendUserAuthentication
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    protected static function getBackendUserAuthentication(): BackendUserAuthentication
    {
        return $GLOBALS['BE_USER'];
    }

    /**
     *   Get current PID in backend.
     *   Uses various fallbacks depending on current view and backend module.
     *   ToDo: Ask somebody, how this can be done simple :)
     */
    public static function getCurrentPid($pageUid = null)
    {
        $context = GeneralUtility::makeInstance(Context::class);

        if (!$pageUid) {
            $pageUid = (int) $GLOBALS['_REQUEST']['popViewId'];
        }
        if (!$pageUid) {
            $pageUid = (int) preg_replace('/(.*)(id=)([0-9]*)(.*)/i', '\\3', $GLOBALS['_REQUEST']['returnUrl']);
        }
        if (!$pageUid) {
            $pageUid = (int) preg_replace('/(.*)(id=)([0-9]*)(.*)/i', '\\3', $GLOBALS['_POST']['returnUrl']);
        }
        if (!$pageUid) {
            $pageUid = (int) preg_replace('/(.*)(id=)([0-9]*)(.*)/i', '\\3', $GLOBALS['_GET']['returnUrl']);
        }
        if (!$pageUid) {
            $pageUid = (int) $GLOBALS['TSFE']->id;
        }
        if (!$pageUid) {
            $pageUid = (int) $_GET['id'];
        }
        if (!$pageUid) {
            $pageUid = 0;
        }
        return $pageUid;
    }
}
