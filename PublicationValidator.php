<?php
namespace UKModules\PublicationValidator;

use ExternalModules\AbstractExternalModule;
use REDCap;

class PublicationValidator extends AbstractExternalModule {
    function getRedcapApiUrl() {
        // Construct the API URL dynamically
        $apiUrl = APP_PATH_WEBROOT_FULL . 'api/';

        return $apiUrl;
    }

    private static function isCheckerPage() {
        $page = isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : "";
        if (preg_match("/ExternalModules\/\?prefix=FlightTracker-Publication-Validator&page=pages%2Fpub_checker/", $_SERVER['REQUEST_URI'])) {
            return TRUE;
        }
        return FALSE;
    }

    function redcap_module_api($action, $payload, $project_id, $user_id, $format, $returnFormat, $csvDelim, $token) {
        if ($returnFormat != "json") {
            return $this->framework->apiErrorResponse("This API only supports JSON as return format!", 400);
        }
        switch ($action) {
            case "get-citations-by-userid": return $this->getCitationsByUserID($payload, $token);
        }
    }

    // Select users for whom the validation survey was completed
    function getCompleted() {
        $form = $this->getProjectSetting('validation_form') ?? 'pub_validation';
        $forms = array($form, 'services');
        $fields = array('record_id', 'linkblue', 'name');
        $fields = array_merge($fields, REDCap::getFieldNames($forms[0]), REDCap::getFieldNames($forms[1]));

        $filter = '['.$form.'_complete]=2';
        $params = array('return_format'=>'json-array', 'fields'=>$fields, 'filterLogic'=>$filter);
        $records = REDCap::getData($params);

        // Loop through each record to remap the keys
        foreach ($records as &$record) {
            // We look for keys matching 'year' followed by a digit (e.g., year1, year2)
            foreach ($record as $key => $value) {
                if (preg_match('/^year(\d+)$/', $key, $matches)) {
                    $yearNumber = $matches[1]; // The '1' in 'year1'
                    $actualYearValue = trim($value);

                    // Check if the value is actually a 4-digit year (the morphology check)
                    if (!empty($actualYearValue) && preg_match('/^\d{4}$/', $actualYearValue)) {
                        $targetKey = "services_req_year" . $yearNumber;

                        // If the corresponding services_req key exists, rename it
                        if (isset($record[$targetKey])) {
                            $newKeyName = "services_req_" . $actualYearValue;
                            $record[$newKeyName] = $record[$targetKey];

                            // Clean up the old generic key
                            unset($record[$targetKey]);
                        }
                    }
                }
            }
        }
        unset($record); // Break reference

        return $records;
    }

    function getCitationsByUserID($payload, $token) {
        $userID = trim((string)($payload['user_id'] ?? ''));
        if ($userID === '') {
            return $this->framework->apiErrorResponse("Must specify 'user_id'!", 400);
        }

        return $this->fetchCitations($userID);
    }

    /* ------------------------------------------------------------------ *
     *  Citation retrieval
     *
     *  All of this runs server side. The cohort API tokens used to be echoed
     *  into the survey page and the API was called straight from the browser,
     *  which meant every survey respondent could read the tokens out of the
     *  page source and export those projects themselves.
     * ------------------------------------------------------------------ */

    /**
     * Configured cohorts, as [['token' => ..., 'name' => ...], ...].
     *
     * Blank repeat instances and repeated tokens are discarded. The configured
     * cohort name travels with the token so diagnostics can say which project
     * "cohort 4" actually is.
     */
    private function getCohorts() {
        $tokens = $this->getProjectSetting('cohort-api-key');
        $names = $this->getProjectSetting('cohort-api-project-name');

        if (empty($tokens)) {
            return [];
        }
        if (!is_array($tokens)) {
            $tokens = [$tokens];
        }
        if (!is_array($names)) {
            $names = ($names === null || $names === '') ? [] : [$names];
        }

        $clean = [];
        $seen = [];
        foreach ($tokens as $i => $token) {
            $token = trim((string)$token);
            // A repeat instance saved with an empty key would otherwise produce a
            // guaranteed API failure on every survey load.
            if ($token === '' || isset($seen[$token])) {
                continue;
            }
            $seen[$token] = true;

            $name = isset($names[$i]) ? trim((string)$names[$i]) : '';
            $clean[] = ['token' => $token, 'name' => $name !== '' ? $name : null];
        }

        return array_values($clean);
    }

    /** Configured cohort API tokens, with blank repeat instances discarded. */
    private function getCohortTokens() {
        return array_column($this->getCohorts(), 'token');
    }

    /** The local field holding the institutional ID (linkblue at UK). */
    private function getIdentifierField() {
        $field = trim((string)$this->getProjectSetting('identifier_field'));
        return $field !== '' ? $field : 'linkblue';
    }

    /**
     * Decide whose citations to load.
     *
     * The endpoint is reachable without authentication, so we do not simply
     * trust an ID supplied by the caller: we read it off the survey record
     * first. The submitted value is only used as a fallback for records where
     * the identifier is piped into the page but not yet saved.
     */
    private function resolveSurveyUserId($payload, $project_id, $record, $event_id) {
        $field = $this->getIdentifierField();

        if ($record !== null && $record !== '') {
            $params = [
                'project_id' => $project_id,
                'records' => [$record],
                'fields' => [$field],
                'return_format' => 'json-array'
            ];
            if (!empty($event_id)) {
                $params['events'] = [$event_id];
            }

            $rows = \REDCap::getData($params);
            foreach ((array)$rows as $row) {
                if (!empty($row[$field])) {
                    return trim((string)$row[$field]);
                }
            }
        }

        return trim((string)($payload['userid'] ?? ''));
    }

    /** REDCap logic strings are single quoted, so literal quotes must be escaped. */
    private static function escapeForLogic($value) {
        return str_replace(["\\", "'"], ["\\\\", "\\'"], (string)$value);
    }

    /**
     * Map an API token to a project on this REDCap instance.
     *
     * Cohort projects normally live on the same server, so we can read them
     * directly instead of making an HTTP call back to our own webroot. That
     * round trip is both slower and fragile: under Docker, APP_PATH_WEBROOT_FULL
     * contains the host's published port, which the web container itself cannot
     * connect to, so every cohort request fails with connection refused.
     */
    private function getProjectIdForToken($token) {
        try {
            $result = $this->query(
                "SELECT project_id FROM redcap_user_rights WHERE api_token = ? LIMIT 1",
                [$token]
            );
            $row = $result ? $result->fetch_assoc() : null;
            return $row && isset($row['project_id']) ? (int)$row['project_id'] : null;
        } catch (\Throwable $e) {
            return null; // fall back to the HTTP path
        }
    }

    /** Field names present in a given project, cached for the request. */
    private function getProjectFields($pid) {
        static $cache = [];

        if (!isset($cache[$pid])) {
            $dd = \REDCap::getDataDictionary($pid, 'array');
            $cache[$pid] = is_array($dd) ? array_keys($dd) : [];
        }

        return $cache[$pid];
    }

    private function projectHasField($pid, $field) {
        return in_array($field, $this->getProjectFields($pid), true);
    }

    /** The record ID field is always the first field in the data dictionary. */
    private function getRecordIdField($pid) {
        $fields = $this->getProjectFields($pid);
        return !empty($fields) ? $fields[0] : 'record_id';
    }

    /**
     * Does a cohort's identifier_userid value refer to this user?
     *
     * Tolerant on purpose: the stored value may carry stray whitespace, differ in
     * case, or list several IDs for one scholar. An exact API filter match on the
     * raw value silently returns nobody in all three cases.
     */
    public static function identifierMatches($fieldValue, $userid) {
        $needle = strtolower(trim((string)$userid));
        if ($needle === '') {
            return false;
        }

        foreach (preg_split('/[\s,;|]+/', (string)$fieldValue) as $candidate) {
            if (strtolower(trim($candidate)) === $needle) {
                return true;
            }
        }

        return false;
    }

    /**
     * Record IDs in a cohort project belonging to this user.
     *
     * Deliberately does NOT use filterLogic. REDCap parses filter logic against
     * the *current* project's data dictionary rather than the one named by
     * project_id, and the validation project has no identifier_userid field, so
     * the logic silently resolved to nothing and every cohort came back empty.
     *
     * Matching here is also more forgiving than an exact API filter: it trims,
     * ignores case, and handles an identifier field holding several IDs for one
     * scholar.
     */
    private function findRecordsForUser($pid, $userid, &$nearMisses = null) {
        if (!$this->projectHasField($pid, 'identifier_userid')) {
            throw new \Exception("Project {$pid} has no identifier_userid field.");
        }

        $recordIdField = $this->getRecordIdField($pid);

        $rows = \REDCap::getData([
            'project_id' => $pid,
            'fields' => array_values(array_unique([$recordIdField, 'identifier_userid'])),
            'return_format' => 'json-array'
        ]);

        $needle = strtolower(trim((string)$userid));
        $records = [];
        $nearMisses = [];

        foreach ((array)$rows as $row) {
            $value = trim((string)($row['identifier_userid'] ?? ''));
            if ($value === '') {
                continue;
            }

            if (self::identifierMatches($value, $userid)) {
                $records[] = (string)($row[$recordIdField] ?? '');
            } elseif ($needle !== '' && stripos($value, $needle) !== false) {
                /*
                 * Contains the ID but did not match as a whole token -- an email
                 * address, a suffix, a typo. Reported only; matching behaviour is
                 * unchanged, so this cannot move any count on its own. A record
                 * listed here is one whose citations were never requested.
                 */
                $nearMisses[] = [
                    'record' => (string)($row[$recordIdField] ?? ''),
                    'value' => $value
                ];
            }
        }

        $records = array_filter(array_unique($records), function ($r) { return $r !== ''; });
        return array_values($records);
    }

    /**
     * Instances of every publication-bearing repeating form on a scholar's record.
     *
     * The module reads citation_* and nothing else. If a cohort holds publications
     * on another instrument -- FlightTracker keeps preprints, ERIC records and
     * patents apart from citations -- they are invisible to every other figure on
     * the diagnostics page, because no row for them is ever requested. Counting
     * instances via each form's _complete field rather than a content field, so a
     * sparsely filled instance still registers.
     */
    private function inventoryPublicationForms($pid, array $records) {
        if (empty($records)) {
            return [];
        }

        $dd = \REDCap::getDataDictionary($pid, 'array');
        if (!is_array($dd)) {
            return [];
        }

        $forms = [];
        foreach ($dd as $field => $meta) {
            $form = (string)($meta['form_name'] ?? '');
            if ($form !== '' && preg_match('/citation|eric|preprint|publication|patent|abstract|grant/i', $form)) {
                $forms[$form] = true;
            }
        }
        if (empty($forms)) {
            return [];
        }

        $fields = [];
        foreach (array_keys($forms) as $form) {
            $fields[] = $form . '_complete';
        }

        try {
            $rows = \REDCap::getData([
                'project_id' => $pid,
                'records' => $records,
                'fields' => $fields,
                'return_format' => 'json-array'
            ]);
        } catch (\Throwable $e) {
            return [];
        }

        $counts = [];
        foreach ((array)$rows as $row) {
            $instrument = trim((string)($row['redcap_repeat_instrument'] ?? ''));
            if ($instrument === '') {
                continue;
            }
            $counts[$instrument] = ($counts[$instrument] ?? 0) + 1;
        }

        ksort($counts);
        return $counts;
    }

    /** Citation rows for an already-resolved set of record IDs. */
    private function fetchRowsForRecords($pid, array $records, array $fields) {
        if (empty($records)) {
            return [];
        }

        $rows = \REDCap::getData([
            'project_id' => $pid,
            'records' => $records,
            'fields' => $fields,
            'return_format' => 'json-array'
        ]);

        return is_array($rows) ? $rows : [];
    }

    /** Read one cohort project directly, no HTTP involved. */
    private function fetchFromProject($pid, $userid, array $fields) {
        return $this->fetchRowsForRecords($pid, $this->findRecordsForUser($pid, $userid), $fields);
    }

    /** One cohort export over HTTP, for tokens belonging to another REDCap server. */
    private function callCohortApi($token, $userid, array $fields) {
        $data = [
            'token' => $token,
            'content' => 'record',
            'action' => 'export',
            'format' => 'json',
            'type' => 'eav',
            'fields' => $fields,
            'rawOrLabel' => 'label',
            'rawOrLabelHeaders' => 'raw',
            'exportCheckboxLabel' => 'false',
            'exportSurveyFields' => 'false',
            'exportDataAccessGroups' => 'false',
            'returnFormat' => 'json',
            'filterLogic' => "[identifier_userid]='" . self::escapeForLogic($userid) . "'"
        ];

        $ch = curl_init($this->getRedcapApiUrl());
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_TIMEOUT => 30,
        ]);

        $response = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        $ch = null;

        if ($response === false) {
            throw new \Exception("cURL error: " . $curlError);
        }
        if ($status >= 400) {
            throw new \Exception("REDCap API returned HTTP {$status}: " . substr((string)$response, 0, 200));
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            throw new \Exception("Could not parse the API response.");
        }
        if (isset($decoded['error'])) {
            throw new \Exception((string)$decoded['error']);
        }

        return $decoded;
    }

    /**
     * Rebuild EAV rows into one row per citation.
     *
     * Keyed on record + instrument + instance. Keying on the repeat instance
     * alone collides whenever the filter matches more than one record, and
     * instance 1 of the second record silently overwrites the first.
     */
    public static function flattenEav($rows) {
        $byKey = [];

        foreach ((array)$rows as $row) {
            if (!isset($row['field_name'])) {
                continue;
            }

            $key = ($row['record'] ?? '') . '||'
                 . ($row['redcap_repeat_instrument'] ?? '') . '||'
                 . ($row['redcap_repeat_instance'] ?? '');

            if (!isset($byKey[$key])) {
                $byKey[$key] = [
                    'record' => $row['record'] ?? '',
                    'redcap_repeat_instance' => $row['redcap_repeat_instance'] ?? ''
                ];
            }

            $byKey[$key][$row['field_name']] = $row['value'] ?? '';
        }

        return array_values($byKey);
    }

    /**
     * Pull a 4 digit year out of whatever FlightTracker recorded.
     *
     * This deliberately does string extraction rather than date parsing. The
     * browser used to do `new Date(citation_date).getFullYear()`, which parses a
     * date-only string as UTC midnight but reads the year back in local time, so
     * east of Greenwich-minus-nothing a "2024-01-01" citation reported 2023.
     * FlightTracker writes 01-01 whenever only the publication year is known,
     * which hid whole years of citations behind the year filter.
     */
    public static function citationYear(array $citation) {
        $raw = '';
        if (!empty($citation['citation_date'])) {
            $raw = $citation['citation_date'];
        } elseif (!empty($citation['citation_year'])) {
            $raw = $citation['citation_year'];
        }

        if (preg_match('/(\d{4})/', (string)$raw, $matches)) {
            return $matches[1];
        }
        return null;
    }

    /**
     * Accept either shape: EAV rows (which need rebuilding) or the flat rows that
     * REDCap::getData already returns one-per-instance.
     */
    public static function normalizeRows($rows) {
        $rows = (array)$rows;

        foreach ($rows as $row) {
            if (is_array($row) && array_key_exists('field_name', $row)) {
                return self::flattenEav($rows);
            }
            break; // the first row tells us which shape we have
        }

        return array_values($rows);
    }

    /** A fresh accumulator for reconciliation counts. */
    public static function newStats() {
        return [
            'rows_retrieved' => 0,
            'dropped_no_pmid' => 0,
            'dropped_no_year' => 0,
            'duplicates_collapsed' => 0,
            'cross_year_duplicates' => 0,
            'missing_citation_text' => 0,
            'year_bucket_entries' => 0,
            'pmids' => [],
            'dropped_pmids' => [],
            // pmid => how many rows carried it, and which years it landed under.
            // The dedup is the prime suspect whenever the source total is higher
            // than ours, so it has to be inspectable rather than just counted.
            'pmid_rows' => [],
            'pmid_years' => []
        ];
    }

    /**
     * The reportable view of the accumulator, without the internal PMID sets.
     *
     * Note what this can and cannot tell you. Every figure here is derived from
     * rows that were already retrieved, and the increments in groupByYear() make
     * the following an identity rather than a finding:
     *
     *   rows_retrieved
     *     - dropped_no_pmid - dropped_no_year
     *     - duplicates_collapsed - cross_year_duplicates
     *     = unique_publications
     *
     * All four deductions belong in that sum; earlier versions of the diagnostics
     * page named only the first two, which made the collapsed duplicates look
     * like an unexplained shortfall. Because the sum always balances, it is also
     * blind to publications that were never fetched in the first place -- see
     * 'cohort_coverage' in fetchCitations() for that.
     */
    public static function summarizeStats(array $stats) {
        $accountedFor = $stats['dropped_no_pmid']
                      + $stats['dropped_no_year']
                      + $stats['duplicates_collapsed']
                      + $stats['cross_year_duplicates'];

        return [
            // Deductions between rows retrieved and unique publications, and the
            // residual, which is zero unless the accounting itself has drifted.
            'accounted_for' => $accountedFor,
            'unaccounted' => $stats['rows_retrieved'] - $accountedFor - count($stats['pmids']),
            // Rows as they came back from the cohorts, before any filtering
            'rows_retrieved' => $stats['rows_retrieved'],
            // The number to compare against the source: distinct publications collected
            'unique_publications' => count($stats['pmids']),
            // Everything below accounts for the gap between those two figures
            'dropped_no_pmid' => $stats['dropped_no_pmid'],
            'dropped_no_year' => $stats['dropped_no_year'],
            'dropped_no_year_unique' => count($stats['dropped_pmids']),
            'duplicates_collapsed' => $stats['duplicates_collapsed'],
            'cross_year_duplicates' => $stats['cross_year_duplicates'],
            'missing_citation_text' => $stats['missing_citation_text'],
            'year_bucket_entries' => $stats['year_bucket_entries'],

            /*
             * The evidence for the dedup, so "we collapsed 215 rows" can be
             * checked rather than taken on trust. pmid_list is the thing to diff
             * against the source: whatever the source holds that is not in this
             * list was never retrieved, and whatever appears here that the source
             * does not recognise points at the dedup key instead.
             */
            'pmid_list' => self::sortedPmids($stats),
            'rows_per_pmid' => self::multiplicityHistogram($stats['pmid_rows']),
            'multi_year_pmids' => self::multiYearPmids($stats),
            'suspicious_pmids' => self::suspiciousPmids($stats)
        ];
    }

    /** Distinct PMIDs collected, in a stable order for diffing against a source. */
    public static function sortedPmids(array $stats) {
        $pmids = array_map('strval', array_keys($stats['pmids']));
        sort($pmids, SORT_NATURAL);
        return $pmids;
    }

    /** [rows carried by a publication => how many publications had that many]. */
    public static function multiplicityHistogram(array $pmidRows) {
        $hist = [];
        foreach ($pmidRows as $count) {
            $hist[$count] = ($hist[$count] ?? 0) + 1;
        }
        ksort($hist, SORT_NUMERIC);
        return $hist;
    }

    /** Publications whose rows disagreed about the year, as pmid => [years]. */
    public static function multiYearPmids(array $stats) {
        $out = [];
        foreach ($stats['pmid_years'] as $pmid => $years) {
            if (count($years) > 1) {
                $list = array_map('strval', array_keys($years));
                sort($list, SORT_NATURAL);
                $out[(string)$pmid] = $list;
            }
        }
        return $out;
    }

    /**
     * PMIDs that do not look like PMIDs.
     *
     * A placeholder written into citation_pmid -- "0", "NA", an empty-ish value
     * that survived the trim -- is not caught by the dropped_no_pmid check, and
     * every row carrying it collapses into a single bogus publication. That
     * silently loses real publications and looks exactly like a shortfall.
     */
    public static function suspiciousPmids(array $stats) {
        $bad = [];
        foreach (array_keys($stats['pmids']) as $pmid) {
            $pmid = (string)$pmid;
            if (!preg_match('/^\d{4,9}$/', $pmid)) {
                $bad[$pmid] = $stats['pmid_rows'][$pmid] ?? 0;
            }
        }
        return $bad;
    }

    /**
     * Fold flattened citation rows into [year => [pmid => citation]].
     *
     * $stats accumulates a reconciliation trail across cohorts so the count of
     * publications actually collected can be compared against the source, and any
     * shortfall attributed to a specific cause rather than guessed at.
     */
    public static function groupByYear(array $flatRows, array $grouped = [], &$stats = null) {
        if (!is_array($stats)) {
            $stats = self::newStats();
        }

        foreach ($flatRows as $row) {
            $stats['rows_retrieved']++;

            $pmid = trim((string)($row['citation_pmid'] ?? ''));
            if ($pmid === '') {
                $stats['dropped_no_pmid']++;
                continue;
            }

            $year = self::citationYear($row);
            if ($year === null) {
                $stats['dropped_no_year']++;
                $stats['dropped_pmids'][$pmid] = true;
                continue;
            }

            // Recorded before the dedup decision, so the trail covers the rows
            // that are about to be collapsed as well as the one that is kept.
            $stats['pmid_rows'][$pmid] = ($stats['pmid_rows'][$pmid] ?? 0) + 1;
            $stats['pmid_years'][$pmid][(string)$year] = true;

            if (!isset($grouped[$year])) {
                $grouped[$year] = [];
            }
            if (isset($grouped[$year][$pmid])) {
                $stats['duplicates_collapsed']++;
                continue; // already seen, possibly from another cohort
            }

            // A missing full citation used to throw in the browser and abort the
            // entire render, leaving the respondent with an empty form.
            $full = trim((string)($row['citation_full_citation'] ?? ''));
            if ($full === '') {
                $stats['missing_citation_text']++;
            }

            $grouped[$year][$pmid] = [
                'pmid' => $pmid,
                'citation' => $full !== '' ? $full : "PMID {$pmid} (citation text unavailable)"
            ];

            $stats['year_bucket_entries']++;

            // The same PMID can carry different dates in different cohorts and so
            // land in two year buckets. It is still one publication.
            if (isset($stats['pmids'][$pmid])) {
                $stats['cross_year_duplicates']++;
            }
            $stats['pmids'][$pmid] = true;
        }

        return $grouped;
    }

    /** Query every configured cohort and return citations grouped by year. */
    private function fetchCitations($userid) {
        $cohorts = $this->getCohorts();

        $baseFields = ['citation_pmid', 'citation_full_citation', 'citation_date'];
        $withYear = array_merge($baseFields, ['citation_year']);

        $grouped = [];
        $failed = 0;
        $noMatch = 0;
        $noRows = 0;
        $diagnostics = [];
        $stats = self::newStats();
        $perCohort = [];
        $cohortPmidSets = [];
        $nearMissTotal = 0;

        foreach ($cohorts as $i => $cohort) {
            $token = $cohort['token'];
            $matched = null; // record count, or null when the cohort was read over HTTP
            $nearMisses = [];

            try {
                $pid = $this->getProjectIdForToken($token);

                if ($pid !== null) {
                    // Same server: read it straight out of the database
                    $fields = $this->projectHasField($pid, 'citation_year') ? $withYear : $baseFields;
                    // Resolved here rather than inside fetchFromProject so that a
                    // cohort matching nobody can be reported. That case produces no
                    // rows at all, so no row-level counter below ever sees it.
                    $matched = $this->findRecordsForUser($pid, $userid, $nearMisses);
                    $rows = $this->fetchRowsForRecords($pid, $matched, $fields);
                } else {
                    // Genuinely remote token, so fall back to the API over HTTP
                    try {
                        // citation_year is our fallback when citation_date is blank; if a
                        // cohort project lacks the field the API rejects the whole request,
                        // so retry on the base list rather than losing the cohort.
                        $rows = $this->callCohortApi($token, $userid, $withYear);
                    } catch (\Throwable $inner) {
                        $rows = $this->callCohortApi($token, $userid, $baseFields);
                    }
                }

                $rowsBefore = $stats['rows_retrieved'];
                $uniqueBefore = count($stats['pmids']);

                $normalized = self::normalizeRows($rows);

                /*
                 * A second, independent pass over the same rows. The running
                 * dedup makes "new publications" depend on cohort order, which
                 * hides how much any one cohort actually holds; this gives each
                 * cohort a figure that can be compared to the source directly.
                 */
                $cohortStats = self::newStats();
                self::groupByYear($normalized, [], $cohortStats);
                $cohortPmidSets[$i] = array_map('strval', array_keys($cohortStats['pmids']));

                $grouped = self::groupByYear($normalized, $grouped, $stats);

                $cohortRows = $stats['rows_retrieved'] - $rowsBefore;
                $cohortNew = count($stats['pmids']) - $uniqueBefore;

                /*
                 * A cohort can come back empty in two very different ways, and
                 * neither leaves a trace in the row-level counters:
                 *
                 *   no_matching_records - the scholar's ID was not found in this
                 *       cohort's identifier_userid at all, so their publications
                 *       here were never requested;
                 *   no_citation_rows - the scholar is in the project but has no
                 *       citation instances on their record.
                 *
                 * The first is the one that quietly loses publications.
                 */
                if ($matched !== null && count($matched) === 0) {
                    $status = 'no_matching_records';
                    $noMatch++;
                } elseif ($cohortRows === 0) {
                    $status = 'no_citation_rows';
                    $noRows++;
                } else {
                    $status = 'ok';
                }

                $nearMissTotal += count($nearMisses);

                $perCohort[] = [
                    'cohort' => $i + 1,
                    'name' => $cohort['name'],
                    'source' => $pid !== null ? "project {$pid}" : 'remote API',
                    'status' => $status,
                    'matching_records' => $matched === null ? null : count($matched),
                    'near_misses' => $nearMisses,
                    'rows_retrieved' => $cohortRows,
                    'unique_publications' => isset($cohortPmidSets[$i]) ? count($cohortPmidSets[$i]) : null,
                    'exclusive_publications' => null, // filled in once every cohort is known
                    'new_publications' => $cohortNew
                ];

                $diagnostics[] = sprintf(
                    'Cohort %d (%s): %s, %d rows retrieved, %d new publications.',
                    $i + 1,
                    $pid !== null ? "project {$pid}" : 'remote API',
                    $matched === null ? 'record match not determined' : count($matched) . ' matching record(s)',
                    $cohortRows,
                    $cohortNew
                );
            } catch (\Throwable $e) {
                // One unreachable cohort must not wipe out the others.
                $failed++;
                $message = $e->getMessage();
                $perCohort[] = [
                    'cohort' => $i + 1,
                    'name' => $cohort['name'],
                    'source' => 'failed',
                    'status' => 'failed',
                    'matching_records' => null,
                    'near_misses' => [],
                    'rows_retrieved' => null,
                    'unique_publications' => null,
                    'exclusive_publications' => null,
                    'new_publications' => null
                ];
                $diagnostics[] = "Cohort " . ($i + 1) . ": FAILED - " . $message;
                $this->log('Cohort citation lookup failed', [
                    'cohort' => $i + 1,
                    'error' => $message
                ]);
            }
        }

        /*
         * How many cohorts each publication turned up in, and therefore which
         * cohorts are actually pulling their weight. A publication in exactly
         * one cohort is one that would vanish if that cohort stopped matching.
         */
        $pmidCohortCount = [];
        foreach ($cohortPmidSets as $set) {
            foreach ($set as $pmid) {
                $pmidCohortCount[$pmid] = ($pmidCohortCount[$pmid] ?? 0) + 1;
            }
        }
        foreach ($perCohort as &$pc) {
            $idx = $pc['cohort'] - 1;
            if (!isset($cohortPmidSets[$idx])) {
                continue;
            }
            $exclusive = 0;
            foreach ($cohortPmidSets[$idx] as $pmid) {
                if ($pmidCohortCount[$pmid] === 1) {
                    $exclusive++;
                }
            }
            $pc['exclusive_publications'] = $exclusive;
        }
        unset($pc);

        $cohortSpread = [];
        foreach ($pmidCohortCount as $n) {
            $cohortSpread[$n] = ($cohortSpread[$n] ?? 0) + 1;
        }
        ksort($cohortSpread, SORT_NUMERIC);

        ksort($grouped, SORT_STRING);

        $citations = [];
        foreach ($grouped as $year => $rows) {
            $citations[(string)$year] = array_values($rows);
        }

        $result = [
            'citations' => $citations,
            'total_cohorts' => count($cohorts),
            'failed_cohorts' => $failed,
            /*
             * Cohort-level coverage. The 'counts' block below can only ever
             * describe rows that were actually retrieved, so it balances by
             * construction and cannot reveal a cohort that returned nothing.
             * This block is where that shows up.
             */
            'cohort_coverage' => [
                'total' => count($cohorts),
                'contributing' => count($cohorts) - $failed - $noMatch - $noRows,
                'no_matching_records' => $noMatch,
                'no_citation_rows' => $noRows,
                'failed' => $failed,
                // Records that contain this ID somewhere in identifier_userid but
                // did not match as a token, so their citations were never asked for.
                'near_misses' => $nearMissTotal
            ],
            // [cohorts a publication appeared in => how many publications]
            'cohort_spread' => $cohortSpread,
            'counts' => self::summarizeStats($stats),
            'per_cohort' => $perCohort
        ];

        // Off by default: this endpoint is reachable by survey respondents, so the
        // underlying detail is only exposed when an admin opts in.
        if ($this->getProjectSetting('debug_diagnostics')) {
            $result['diagnostics'] = $diagnostics;
        }

        return $result;
    }

    /** Full retrieval result for one user, for reconciliation against the source. */
    public function getCitationSummary($userid) {
        return $this->fetchCitations($userid);
    }

    /** Per-cohort report used by the diagnostics page. Authenticated callers only. */
    public function diagnoseCohorts($userid) {
        $report = [];

        foreach ($this->getCohorts() as $i => $cohort) {
            $token = $cohort['token'];
            $entry = [
                'cohort' => $i + 1,
                'name' => $cohort['name'],
                'project_id' => null,
                'project_title' => null,
                'has_identifier_field' => null,
                'has_citation_year' => null,
                'matching_records' => null,
                'near_misses' => [],
                'citation_rows' => null,
                'form_instances' => [],
                'citations_by_year' => [],
                'error' => null
            ];

            try {
                $pid = $this->getProjectIdForToken($token);
                $entry['project_id'] = $pid;

                if ($pid === null) {
                    $entry['error'] = 'This token was not found in redcap_user_rights.api_token on '
                                    . 'this server, so the module falls back to calling the API over '
                                    . 'HTTP. Under Docker that fallback cannot work: the webroot URL '
                                    . 'uses the host port (8080) but Apache listens on 80 inside the '
                                    . 'container, so the request is refused.';
                    $report[] = $entry;
                    continue;
                }

                // NB: REDCap::getProjectTitle() takes no argument and returns the
                // *current* project, so it cannot be used to name a cohort project.
                $titleResult = $this->query(
                    "SELECT app_title FROM redcap_projects WHERE project_id = ? LIMIT 1",
                    [$pid]
                );
                $titleRow = $titleResult ? $titleResult->fetch_assoc() : null;
                $entry['project_title'] = $titleRow ? $titleRow['app_title'] : "(pid {$pid})";
                $entry['has_identifier_field'] = $this->projectHasField($pid, 'identifier_userid');
                $entry['has_citation_year'] = $this->projectHasField($pid, 'citation_year');

                $nearMisses = [];
                $records = $this->findRecordsForUser($pid, $userid, $nearMisses);
                $entry['matching_records'] = $records;
                $entry['near_misses'] = $nearMisses;

                if (!empty($records)) {
                    $fields = ['citation_pmid', 'citation_full_citation', 'citation_date'];
                    if ($entry['has_citation_year']) {
                        $fields[] = 'citation_year';
                    }

                    $rows = $this->fetchFromProject($pid, $userid, $fields);
                    $entry['citation_rows'] = count($rows);
                    $entry['form_instances'] = $this->inventoryPublicationForms($pid, $records);

                    $grouped = self::groupByYear(self::normalizeRows($rows));
                    ksort($grouped, SORT_STRING);
                    foreach ($grouped as $year => $cites) {
                        $entry['citations_by_year'][(string)$year] = count($cites);
                    }
                }
            } catch (\Throwable $e) {
                $entry['error'] = $e->getMessage();
            }

            $report[] = $entry;
        }

        return $report;
    }

    /** Survey-side endpoint. Declared under no-auth-ajax-actions in config.json. */
    function redcap_module_ajax($action, $payload, $project_id, $record, $instrument, $event_id, $repeat_instance, $survey_hash, $response_id, $survey_queue_hash, $page, $page_full, $user_id, $group_id) {
        if ($action !== 'get-citations') {
            return ['error' => 'Unknown action.', 'citations' => []];
        }

        $userid = $this->resolveSurveyUserId($payload, $project_id, $record, $event_id);
        if ($userid === '') {
            return [
                'error' => 'Could not determine which user this survey belongs to.',
                'citations' => []
            ];
        }

        $result = $this->fetchCitations($userid);
        $result['userid'] = $userid;

        return $result;
    }

    // Hook to modify survey display
    function redcap_survey_page_top($project_id, $record, $instrument, $event_id, $group_id, $repeat_instance) {
        if ($instrument === 'pub_validator') {

            ?>
            <script>
            // Modify survey submit to capture custom mapping data
            $(document).ready(function() {
                // Intercept survey submit
                $('form[name="form"]').on('submit', function(e) {
                    // Collect all publication mappings
                    var publicationMappings = {};

                    // Find all service request mapping selects
                    $('.service-request-publications').each(function() {
                        var serviceRequestId = $(this).attr('id').replace('service_request_', '');
                        var selectedPublications = $(this).val() || [];

                        publicationMappings[serviceRequestId] = selectedPublications;
                    });

                    // Add hidden field to submit the mappings
                    $('<input>')
                        .attr('type', 'hidden')
                        .attr('name', 'publication_mappings')
                        .val(JSON.stringify(publicationMappings))
                        .appendTo($(this));
                });
            });

            // Dynamic population of publication choices
            function populatePublicationChoices() {
                // Use global serviceRequests from previous JavaScript
                serviceRequests.forEach(function(request) {
                    var requestYear = request.year; // Adjust based on your data structure
                    var requestId = request.id;

                    // Find publications after the request year
                    var eligiblePublications = Object.values(all_records).flatMap(function(user) {
                        return Object.entries(user.citations)
                            .filter(function(entry) {
                                return parseInt(entry[0]) >= parseInt(requestYear);
                            })
                            .flatMap(function(entry) {
                                var year = entry[0];
                                return entry[1].map(function(citation, index) {
                                    return {
                                        year: year,
                                        citation: citation,
                                        uniqueId: user.record_id + '_' + year + '_' + index
                                    };
                                });
                            });
                    });

                    // Create select element for each service request
                    var selectHtml = '<div class="form-group">' +
                        '<label for="service_request_' + requestId + '">' +
                        'Service Request: ' + request.question +
                        '</label>' +
                        '<select id="service_request_' + requestId + '" ' +
                        'name="service_request_' + requestId + '" ' +
                        'multiple="multiple" ' +
                        'class="service-request-publications form-control">' +
                        eligiblePublications.map(function(pub) {
                            return '<option value="' + pub.uniqueId + '">' +
                                '[' + pub.year + '] ' + pub.citation +
                                '</option>';
                        }).join('') +
                        '</select>' +
                        '</div>';

                    // Append to a container in your form
                    $('#publication-mapping-container').append(selectHtml);
                });

                // Initialize select2 or any multi-select plugin if desired
                $('.service-request-publications').select2({
                    placeholder: 'Select publications',
                    allowClear: true
                });
            }

            // Run population when document is ready
            $(document).ready(function() {
                populatePublicationChoices();
            });
            </script>
            <?php
            // Add a container for dynamic publication mapping
            echo '<div id="publication-mapping-container"></div>';
        }
    }

    function redcap_survey_page($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $response_id, $repeat_instance) {
        $selected_instrument = $this->getProjectSetting('validation_form');

        if ($instrument === $selected_instrument) {
            /*
             * Survey pages do not get the External Modules JS framework by default,
             * so ExternalModules.ajax() is undefined there. This call injects the
             * framework plus this module's JS object, which is what makes the
             * no-auth get-citations action reachable from a survey.
             */
            $this->initializeJavascriptModuleObject();

            // get the script from url since surveys page doesn't have direct access to modules
            $script_url = $this->getUrl('js/load_publications_by_user.js', true, true);
            $css_url = $this->getUrl('css/survey.css', true, true);
            ?>
                <link rel="stylesheet" href="<?= $css_url ?>">
                <script>
                    // No API tokens here any more -- citations are fetched by the
                    // server through the get-citations ajax action.
                    window.pubValidator = {
                        modulePrefix: <?= json_encode($this->getPrefix()) ?>,
                        identifierField: <?= json_encode($this->getIdentifierField()) ?>,
                        selectedInstrument: <?= json_encode($selected_instrument) ?>
                    };
                    try {
                        window.pubValidator.module = <?= $this->getJavascriptModuleObjectName() ?>;
                    } catch (e) {
                        console.error('Publication Validator: module JS object unavailable.', e);
                    }
                </script>
                <script src="<?= $script_url ?>"></script>
            <?php
        }
    }

    // Save survey response with publication mappings
    function redcap_survey_complete($project_id, $record, $instrument, $event_id, $group_id, $survey_hash, $repeat_instance) {
        $selected_instrument = $this->getProjectSetting('validation_form');
        if ($instrument === $selected_instrument) {
            // Retrieve submitted publication mappings
            $publicationMappings = isset($_POST['publication_mappings']) 
                ? json_decode($_POST['publication_mappings'], true) 
                : [];

            // Save mappings
            $saveData = [
                $record => [
                    $event_id => [
                        'publication_mappings' => json_encode($publicationMappings)
                    ]
                ]
            ];

            // Save the mappings
            $result = \REDCap::saveData(
                $project_id, 
                'array', 
                $saveData, 
                'normal', 
                'YAMLandCSV', 
                'false', 
                true
            );

            // Log any errors
            if (!empty($result['errors'])) {
                $this->log('Error saving publication mappings: ' . print_r($result['errors'], true));
            }
        }
    }
}