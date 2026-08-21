<?php
/** @var \UKModules\PublicationValidator\PublicationValidator $module */

/*
 * Authenticated troubleshooting page. Enter an institutional ID and see exactly
 * what each configured cohort returns, so an empty survey can be traced to a
 * specific cohort rather than guessed at.
 */

$userid = trim((string)($_POST['userid'] ?? ''));
$report = $userid !== '' ? $module->diagnoseCohorts($userid) : null;
$summary = $userid !== '' ? $module->getCitationSummary($userid) : null;
?>

<h1>Publication Validator &mdash; Cohort Diagnostics</h1>

<p style="max-width:60em;">
    Enter the institutional ID (the value stored in
    <code><?= htmlspecialchars($module->getFramework()->getProjectSetting('identifier_field') ?: 'linkblue') ?></code>
    on this project, matched against <code>identifier_userid</code> in each cohort).
</p>

<form method="post" style="margin:16px 0;">
    <input type="text" name="userid" value="<?= htmlspecialchars($userid) ?>"
           placeholder="e.g. mdfili2" style="padding:6px;width:240px;">
    <button type="submit" class="btn btn-primary" style="padding:6px 14px;">Run check</button>
</form>

<?php if ($summary !== null && !empty($summary['counts'])): ?>
    <?php
        $c = $summary['counts'];
        // All four of these sit between "rows retrieved" and "unique publications".
        // The previous version left cross_year_duplicates out of the subtraction
        // while still counting it here, so the balance check below was comparing
        // against the wrong figure and fired whenever a PMID appeared in two years.
        $accountedFor = $c['accounted_for'];
        $unaccounted = $c['unaccounted'];
        $coverage = $summary['cohort_coverage'] ?? null;
        $blankCohorts = $coverage
            ? $coverage['no_matching_records'] + $coverage['no_citation_rows'] + $coverage['failed']
            : 0;
        $displayed = 0;
        foreach ($summary['citations'] as $yearRows) { $displayed += count($yearRows); }
    ?>
    <h2 style="margin-top:24px;">Reconciliation for <?= htmlspecialchars($userid) ?></h2>

    <?php if ($coverage !== null): ?>
        <h3 style="margin-top:18px;">Cohort coverage</h3>
        <p style="max-width:60em;color:#555;margin-top:4px;">
            Read this <em>before</em> the numbers below. The reconciliation table only describes
            rows that were actually retrieved, so it always balances &mdash; it cannot show you a
            cohort that handed back nothing. This is where that shows up.
        </p>

        <div style="display:flex;gap:16px;flex-wrap:wrap;margin:12px 0;">
            <div style="padding:12px 18px;border:1px solid #ccc;background:#fff;min-width:150px;">
                <div style="font-size:1.9em;font-weight:bold;"><?= (int)$coverage['contributing'] ?>
                    <span style="font-size:0.55em;font-weight:normal;color:#555;">of <?= (int)$coverage['total'] ?></span></div>
                <div style="color:#555;">cohorts contributed rows</div>
            </div>
            <div style="padding:12px 18px;border:<?= $coverage['no_matching_records'] > 0 ? '2px solid #d9534f' : '1px solid #ccc' ?>;background:<?= $coverage['no_matching_records'] > 0 ? '#fdf3f2' : '#fff' ?>;min-width:150px;">
                <div style="font-size:1.9em;font-weight:bold;"><?= (int)$coverage['no_matching_records'] ?></div>
                <div style="color:<?= $coverage['no_matching_records'] > 0 ? '#a94442' : '#555' ?>;">
                    <strong>ID not found</strong><br><small>publications here were never requested</small></div>
            </div>
            <div style="padding:12px 18px;border:1px solid #ccc;background:#fff;min-width:150px;">
                <div style="font-size:1.9em;font-weight:bold;"><?= (int)$coverage['no_citation_rows'] ?></div>
                <div style="color:#555;">scholar present,<br>no citation rows</div>
            </div>
            <div style="padding:12px 18px;border:<?= $coverage['failed'] > 0 ? '2px solid #d9534f' : '1px solid #ccc' ?>;background:<?= $coverage['failed'] > 0 ? '#fdf3f2' : '#fff' ?>;min-width:150px;">
                <div style="font-size:1.9em;font-weight:bold;"><?= (int)$coverage['failed'] ?></div>
                <div style="color:<?= $coverage['failed'] > 0 ? '#a94442' : '#555' ?>;">cohorts failed</div>
            </div>
        </div>

        <?php if ($coverage['no_matching_records'] > 0 || $coverage['failed'] > 0): ?>
            <div style="padding:10px;border:1px solid #d9534f;background:#fdf3f2;color:#a94442;margin-bottom:8px;max-width:60em;">
                <strong>This scholar's total is probably short.</strong>
                <?= (int)($coverage['no_matching_records'] + $coverage['failed']) ?> of
                <?= (int)$coverage['total'] ?> cohorts returned no rows for
                <?= htmlspecialchars($userid) ?>. Any publication held only in those cohorts is
                absent from the total, and <em>no line in the table below will account for it</em>,
                because those rows were never fetched. Check the per-cohort tables for which ones,
                then confirm the scholar's ID really is stored in that project's
                <code>identifier_userid</code>.
            </div>
        <?php elseif (!empty($coverage['near_misses'])): ?>
            <div style="padding:10px;border:2px solid #d9534f;background:#fdf3f2;color:#a94442;margin-bottom:8px;max-width:60em;">
                <strong>Every cohort matched, but <?= (int)$coverage['near_misses'] ?>
                record<?= $coverage['near_misses'] === 1 ? '' : 's' ?> went unmatched while
                containing this ID.</strong>
                A scholar can hold more than one record in a cohort, and only the records that
                matched were fetched. Publications on the others are missing from the total with
                nothing in the row accounting to show for it. The offending values are listed under
                the per-cohort table below.
            </div>
        <?php elseif ($blankCohorts > 0): ?>
            <div style="padding:10px;border:1px solid #ccc;background:#f7f7f7;color:#555;margin-bottom:8px;max-width:60em;">
                Every cohort was reachable and matched this scholar. <?= (int)$blankCohorts ?>
                held no citation rows for them, which is expected if they joined that cohort
                without any publications on record.
            </div>
        <?php endif; ?>

        <h3 style="margin-top:22px;">Row accounting</h3>
    <?php endif; ?>

    <div style="display:flex;gap:16px;flex-wrap:wrap;margin:12px 0;">
        <div style="padding:12px 18px;border:1px solid #ccc;background:#fff;min-width:150px;">
            <div style="font-size:1.9em;font-weight:bold;"><?= (int)$c['rows_retrieved'] ?></div>
            <div style="color:#555;">rows retrieved</div>
        </div>
        <div style="padding:12px 18px;border:2px solid #20456b;background:#f2f8ff;min-width:150px;">
            <div style="font-size:1.9em;font-weight:bold;"><?= (int)$c['unique_publications'] ?></div>
            <div style="color:#20456b;"><strong>unique publications</strong><br><small>compare this to the source</small></div>
        </div>
        <div style="padding:12px 18px;border:1px solid #ccc;background:#fff;min-width:150px;">
            <div style="font-size:1.9em;font-weight:bold;"><?= (int)$c['year_bucket_entries'] ?></div>
            <div style="color:#555;">entries across year buckets</div>
        </div>
    </div>

    <table class="dataTable cell-border no-footer" style="border-collapse:collapse;margin-bottom:8px;">
        <tbody>
            <tr><td style="padding:5px 10px;">Rows retrieved from all cohorts</td>
                <td style="padding:5px 10px;text-align:right;"><?= (int)$c['rows_retrieved'] ?></td></tr>
            <tr><td style="padding:5px 10px;">&minus; dropped, no PMID on the row</td>
                <td style="padding:5px 10px;text-align:right;"><?= (int)$c['dropped_no_pmid'] ?></td></tr>
            <tr><td style="padding:5px 10px;">&minus; dropped, no usable date or year
                    (<?= (int)$c['dropped_no_year_unique'] ?> distinct PMIDs)</td>
                <td style="padding:5px 10px;text-align:right;"><?= (int)$c['dropped_no_year'] ?></td></tr>
            <tr><td style="padding:5px 10px;">&minus; duplicates collapsed (same PMID and year)</td>
                <td style="padding:5px 10px;text-align:right;"><?= (int)$c['duplicates_collapsed'] ?></td></tr>
            <tr><td style="padding:5px 10px;">&minus; duplicates collapsed (same PMID, two different years)</td>
                <td style="padding:5px 10px;text-align:right;"><?= (int)$c['cross_year_duplicates'] ?></td></tr>
            <tr style="border-top:2px solid #333;font-weight:bold;">
                <td style="padding:5px 10px;">= unique publications collected</td>
                <td style="padding:5px 10px;text-align:right;"><?= (int)$c['unique_publications'] ?></td></tr>
            <tr><td style="padding:5px 10px;color:#555;">shown with placeholder text (citation text blank at source)</td>
                <td style="padding:5px 10px;text-align:right;color:#555;"><?= (int)$c['missing_citation_text'] ?></td></tr>
        </tbody>
    </table>

    <?php if ($c['rows_retrieved'] > 0 && $unaccounted !== 0): ?>
        <div style="padding:10px;border:1px solid #d9534f;background:#fdf3f2;color:#a94442;margin-bottom:8px;">
            Rows retrieved minus the four deductions above does not equal the unique publications
            kept (<?= (int)$unaccounted ?> unaccounted for). These figures are produced by the same
            pass, so they should always balance &mdash; a residual here means the counting itself
            has a defect, not that a cohort is missing.
        </div>
    <?php endif; ?>

    <p style="max-width:60em;color:#555;">
        <strong>Comparing against FlightTracker:</strong> match <em>unique publications</em> against
        the number of citation instances for this scholar in the source cohorts. All four deduction
        lines above &mdash; not just "no PMID" and "no usable date" &mdash; are legitimate parts of
        that difference: a publication that FlightTracker records more than once, whether under the
        same year or under two different dates, is one publication here.
    </p>
    <p style="max-width:60em;color:#555;">
        <strong>What this table cannot tell you.</strong> Every figure above is derived from rows
        that came back from a cohort, so the column balances by construction. A publication held in
        a cohort that did not match this scholar was never fetched and appears in none of these
        lines. If the source total is higher and the deductions do not close the gap, the answer is
        in <em>Cohort coverage</em> above and the per-cohort tables below, not here. The survey
        itself also displays fewer than the unique total, because each section only offers
        publications from that service year onward.
    </p>

    <?php
        $pmidList = $c['pmid_list'] ?? [];
        $rowsPerPmid = $c['rows_per_pmid'] ?? [];
        $multiYear = $c['multi_year_pmids'] ?? [];
        $suspicious = $c['suspicious_pmids'] ?? [];
        $spread = $summary['cohort_spread'] ?? [];
    ?>

    <?php if (!empty($suspicious)): ?>
        <div style="padding:10px;border:2px solid #d9534f;background:#fdf3f2;color:#a94442;margin:12px 0;max-width:60em;">
            <strong>Placeholder values in <code>citation_pmid</code>.</strong>
            <?= count($suspicious) ?> of the collected "publications" do not look like a PMID:
            <code><?= htmlspecialchars(implode(', ', array_map(function ($k, $v) { return $k . ' (' . $v . ' rows)'; }, array_keys($suspicious), $suspicious))) ?></code>.
            Anything that is not blank passes the no-PMID check, so every row sharing a placeholder
            collapses into one entry &mdash; real publications disappear and the count comes up short
            with nothing to show for it. Each of these is worth opening in the source.
        </div>
    <?php endif; ?>

    <h3 style="margin-top:22px;">Is the dedup right?</h3>
    <p style="max-width:60em;color:#555;margin-top:4px;">
        <?= (int)$c['duplicates_collapsed'] + (int)$c['cross_year_duplicates'] ?> of
        <?= (int)$c['rows_retrieved'] ?> rows were collapsed as repeats, which is most of them, so
        the source total and this one can only be reconciled by looking at the publications
        themselves. Diff the list below against the source: what the source has and this list does
        not was never retrieved, and any PMID here the source does not recognise means the dedup key
        is wrong.
    </p>

    <div style="display:flex;gap:24px;flex-wrap:wrap;margin:12px 0;">
        <div>
            <div style="font-weight:bold;margin-bottom:4px;">Rows per publication</div>
            <table class="dataTable cell-border no-footer" style="border-collapse:collapse;">
                <thead><tr>
                    <th style="text-align:right;padding:4px 10px;">rows</th>
                    <th style="text-align:right;padding:4px 10px;">publications</th>
                </tr></thead>
                <tbody>
                <?php foreach ($rowsPerPmid as $rows => $n): ?>
                    <tr><td style="padding:4px 10px;text-align:right;"><?= (int)$rows ?></td>
                        <td style="padding:4px 10px;text-align:right;"><?= (int)$n ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <div>
            <div style="font-weight:bold;margin-bottom:4px;">Cohorts per publication</div>
            <table class="dataTable cell-border no-footer" style="border-collapse:collapse;">
                <thead><tr>
                    <th style="text-align:right;padding:4px 10px;">cohorts</th>
                    <th style="text-align:right;padding:4px 10px;">publications</th>
                </tr></thead>
                <tbody>
                <?php foreach ($spread as $n => $count): ?>
                    <tr><td style="padding:4px 10px;text-align:right;"><?= (int)$n ?></td>
                        <td style="padding:4px 10px;text-align:right;"><?= (int)$count ?></td></tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p style="color:#555;max-width:22em;margin-top:4px;"><small>
                A publication in only one cohort is one that disappears entirely if that cohort
                stops matching this scholar. These two tables are identical when no cohort holds
                the same PMID twice, which is the healthy case &mdash; a publication carrying more
                rows than cohorts is one being duplicated inside a single project.
            </small></p>
        </div>
    </div>

    <?php if (!empty($multiYear)): ?>
        <p style="max-width:60em;color:#555;">
            <strong><?= count($multiYear) ?> publication<?= count($multiYear) === 1 ? '' : 's' ?>
            recorded under more than one year:</strong>
            <?php $bits = []; foreach ($multiYear as $pmid => $years) { $bits[] = $pmid . ' (' . implode(', ', $years) . ')'; } ?>
            <code><?= htmlspecialchars(implode('; ', $bits)) ?></code>.
            These are counted once, but they appear in each of those year sections on the survey.
        </p>
    <?php endif; ?>

    <p style="margin:12px 0 4px;">
        <strong><?= count($pmidList) ?> PMIDs collected</strong> &mdash; paste into a diff against
        the source list:
    </p>
    <textarea readonly rows="4" style="width:100%;max-width:60em;font-family:monospace;font-size:0.9em;"
              onclick="this.select();"><?= htmlspecialchars(implode(', ', $pmidList)) ?></textarea>

    <?php if (!empty($summary['per_cohort'])): ?>
        <table class="dataTable cell-border no-footer" style="border-collapse:collapse;margin:12px 0;">
            <thead><tr>
                <th style="text-align:left;padding:6px;">Cohort</th>
                <th style="text-align:left;padding:6px;">Source</th>
                <th style="text-align:left;padding:6px;">Outcome</th>
                <th style="text-align:right;padding:6px;">Matching records</th>
                <th style="text-align:right;padding:6px;">Rows</th>
                <th style="text-align:right;padding:6px;">Publications here</th>
                <th style="text-align:right;padding:6px;">Only here</th>
                <th style="text-align:right;padding:6px;">New publications</th>
            </tr></thead>
            <tbody>
            <?php foreach ($summary['per_cohort'] as $pc): ?>
                <?php
                    $status = $pc['status'] ?? ($pc['source'] === 'failed' ? 'failed' : 'ok');
                    $labels = [
                        'ok' => ['contributed', 'transparent', '#333'],
                        'no_matching_records' => ['ID not found here', '#fdf3f2', '#a94442'],
                        'no_citation_rows' => ['no citation rows', '#fffbe6', '#7a6000'],
                        'failed' => ['failed', '#fdf3f2', '#a94442']
                    ];
                    list($label, $bg, $fg) = $labels[$status] ?? [$status, 'transparent', '#333'];
                ?>
                <tr style="background:<?= $bg ?>;">
                    <td style="padding:6px;">
                        <?= (int)$pc['cohort'] ?>
                        <?php if (!empty($pc['name'])): ?>
                            <br><small><?= htmlspecialchars((string)$pc['name']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td style="padding:6px;"><?= htmlspecialchars((string)$pc['source']) ?></td>
                    <td style="padding:6px;color:<?= $fg ?>;"><?= htmlspecialchars($label) ?></td>
                    <td style="padding:6px;text-align:right;"><?= !isset($pc['matching_records']) || $pc['matching_records'] === null ? '&mdash;' : (int)$pc['matching_records'] ?></td>
                    <td style="padding:6px;text-align:right;"><?= $pc['rows_retrieved'] === null ? '&mdash;' : (int)$pc['rows_retrieved'] ?></td>
                    <td style="padding:6px;text-align:right;"><?= !isset($pc['unique_publications']) ? '&mdash;' : (int)$pc['unique_publications'] ?></td>
                    <td style="padding:6px;text-align:right;"><?= !isset($pc['exclusive_publications']) ? '&mdash;' : (int)$pc['exclusive_publications'] ?></td>
                    <td style="padding:6px;text-align:right;"><?= $pc['new_publications'] === null ? '&mdash;' : (int)$pc['new_publications'] ?></td>
                </tr>
                <?php if (!empty($pc['near_misses'])): ?>
                    <tr style="background:#fffbe6;">
                        <td colspan="7" style="padding:6px;color:#7a6000;">
                            <strong>Not matched, but contains this ID:</strong>
                            <?php $nm = []; foreach ($pc['near_misses'] as $miss) { $nm[] = $miss['value'] . ' (record ' . $miss['record'] . ')'; } ?>
                            <?= htmlspecialchars(implode('; ', $nm)) ?>.
                            The citations on these records were never requested.
                        </td>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p style="color:#555;max-width:60em;">
            "New publications" counts only PMIDs not already contributed by an earlier cohort, so the
            column sums to the unique total. A cohort showing rows but zero new publications is
            entirely overlapping with ones already counted &mdash; that is fine. "Publications here"
            is that cohort counted on its own, independent of the others and of their order, so it
            is the column to compare against a per-cohort figure from the source. A cohort reading
            <strong>ID not found here</strong> is the one to chase: this scholar's publications in
            that project were never requested, and nothing in the row accounting above reflects it.
            "Matching records" is shown as &mdash; for cohorts read over HTTP, where the module
            cannot see how many records the filter matched.
        </p>
    <?php endif; ?>
<?php endif; ?>

<?php if ($report !== null): ?>
    <h2 style="margin-top:24px;">Per-cohort detail</h2>
    <?php if (empty($report)): ?>
        <div style="padding:12px;border:1px solid #d9534f;background:#fdf3f2;">
            No cohort API keys are configured for this project.
        </div>
    <?php else: ?>
        <table class="dataTable cell-border no-footer" style="width:100%;border-collapse:collapse;">
            <thead>
                <tr>
                    <th style="text-align:left;padding:6px;">#</th>
                    <th style="text-align:left;padding:6px;">Project</th>
                    <th style="text-align:left;padding:6px;">identifier_userid</th>
                    <th style="text-align:left;padding:6px;">citation_year</th>
                    <th style="text-align:left;padding:6px;">Matching records</th>
                    <th style="text-align:left;padding:6px;">Citation rows</th>
                    <th style="text-align:left;padding:6px;">Instances on record</th>
                    <th style="text-align:left;padding:6px;">By year</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($report as $row): ?>
                <?php
                    $bad = !empty($row['error'])
                        || $row['has_identifier_field'] === false
                        || (is_array($row['matching_records']) && count($row['matching_records']) === 0);
                ?>
                <tr style="background:<?= $bad ? '#fdf3f2' : '#f4faf4' ?>;">
                    <td style="padding:6px;vertical-align:top;">
                        <?= (int)$row['cohort'] ?>
                        <?php if (!empty($row['name'])): ?>
                            <br><small><?= htmlspecialchars((string)$row['name']) ?></small>
                        <?php endif; ?>
                    </td>
                    <td style="padding:6px;vertical-align:top;">
                        <?php if ($row['project_id'] !== null): ?>
                            <?= htmlspecialchars((string)$row['project_title']) ?>
                            <br><small>pid <?= (int)$row['project_id'] ?></small>
                        <?php else: ?>
                            <em>not on this server</em>
                        <?php endif; ?>
                    </td>
                    <td style="padding:6px;vertical-align:top;">
                        <?= $row['has_identifier_field'] === null ? '&mdash;' : ($row['has_identifier_field'] ? 'yes' : '<strong>MISSING</strong>') ?>
                    </td>
                    <td style="padding:6px;vertical-align:top;">
                        <?= $row['has_citation_year'] === null ? '&mdash;' : ($row['has_citation_year'] ? 'yes' : 'no') ?>
                    </td>
                    <td style="padding:6px;vertical-align:top;">
                        <?php if (is_array($row['matching_records'])): ?>
                            <?= count($row['matching_records']) ?>
                            <?php if (!empty($row['matching_records'])): ?>
                                <br><small><?= htmlspecialchars(implode(', ', array_slice($row['matching_records'], 0, 10))) ?></small>
                            <?php endif; ?>
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </td>
                    <td style="padding:6px;vertical-align:top;"><?= $row['citation_rows'] === null ? '&mdash;' : (int)$row['citation_rows'] ?></td>
                    <td style="padding:6px;vertical-align:top;">
                        <?php if (!empty($row['form_instances'])): ?>
                            <?php foreach ($row['form_instances'] as $form => $n): ?>
                                <?php
                                    // A publication-bearing form the module does not read at all.
                                    $unread = stripos($form, 'citation') === false;
                                    // More citation instances on the record than rows we got back.
                                    $short = !$unread && $row['citation_rows'] !== null && $n > (int)$row['citation_rows'];
                                ?>
                                <span style="<?= ($unread || $short) ? 'color:#a94442;font-weight:bold;' : '' ?>">
                                    <?= htmlspecialchars((string)$form) ?>: <?= (int)$n ?>
                                </span><br>
                            <?php endforeach; ?>
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </td>
                    <td style="padding:6px;vertical-align:top;">
                        <?php if (!empty($row['citations_by_year'])): ?>
                            <?php foreach ($row['citations_by_year'] as $year => $count): ?>
                                <?= htmlspecialchars((string)$year) ?>: <?= (int)$count ?><br>
                            <?php endforeach; ?>
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </td>
                </tr>
                <?php if (!empty($row['near_misses'])): ?>
                    <tr style="background:#fffbe6;">
                        <td colspan="8" style="padding:6px;color:#7a6000;">
                            <strong>Records containing this ID that did not match:</strong>
                            <?php $nm = []; foreach ($row['near_misses'] as $miss) { $nm[] = $miss['value'] . ' (record ' . $miss['record'] . ')'; } ?>
                            <?= htmlspecialchars(implode('; ', $nm)) ?>
                        </td>
                    </tr>
                <?php endif; ?>
                <?php if (!empty($row['error'])): ?>
                    <tr style="background:#fdf3f2;">
                        <td colspan="8" style="padding:6px;color:#a94442;">
                            <strong>Error:</strong> <?= htmlspecialchars($row['error']) ?>
                        </td>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>

        <p style="margin-top:16px;max-width:60em;color:#555;">
            <strong>Reading this:</strong> zero matching records means the ID was not found in that
            cohort's <code>identifier_userid</code> field &mdash; this is the failure that silently
            removes publications from the total, since nothing was ever fetched to be counted.
            Matching records but zero citation rows means the scholar exists there but has no
            citation instances. Citation rows but nothing under "by year" means the citations have
            neither a usable <code>citation_date</code> nor <code>citation_year</code>.
        </p>
        <p style="margin-top:8px;max-width:60em;color:#555;">
            <strong>"Instances on record"</strong> counts every instance of each publication-bearing
            repeating form on the matched record, taken from the form's <code>_complete</code> field
            rather than from any content field. Red means the module never reads it: either a form
            other than <code>citation</code> (FlightTracker keeps preprints, ERIC records and patents
            separately, and none of them reach the survey), or more citation instances on the record
            than citation rows came back, which would mean rows are being lost in transit. If the
            citation count here matches the rows retrieved and there is no red, the cohort has given
            up everything it holds, and a higher figure at the source is coming from somewhere other
            than this project.
        </p>
        <p style="margin-top:8px;max-width:60em;color:#555;">
            The "by year" counts here are computed per cohort in isolation, so the same publication
            appears once under every cohort that holds it. They will not sum to the unique total in
            the reconciliation above, and are not meant to &mdash; use the per-cohort "New
            publications" column for that.
        </p>
    <?php endif; ?>
<?php endif; ?>
