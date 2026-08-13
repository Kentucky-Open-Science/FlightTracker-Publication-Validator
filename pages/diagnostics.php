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
        $accountedFor = $c['dropped_no_pmid'] + $c['dropped_no_year']
                      + $c['duplicates_collapsed'] + $c['cross_year_duplicates'];
        $displayed = 0;
        foreach ($summary['citations'] as $yearRows) { $displayed += count($yearRows); }
    ?>
    <h2 style="margin-top:24px;">Reconciliation for <?= htmlspecialchars($userid) ?></h2>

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
            <tr><td style="padding:5px 10px;">&nbsp;&nbsp;same PMID landing in two different years</td>
                <td style="padding:5px 10px;text-align:right;"><?= (int)$c['cross_year_duplicates'] ?></td></tr>
            <tr style="border-top:2px solid #333;font-weight:bold;">
                <td style="padding:5px 10px;">= unique publications collected</td>
                <td style="padding:5px 10px;text-align:right;"><?= (int)$c['unique_publications'] ?></td></tr>
            <tr><td style="padding:5px 10px;color:#555;">shown with placeholder text (citation text blank at source)</td>
                <td style="padding:5px 10px;text-align:right;color:#555;"><?= (int)$c['missing_citation_text'] ?></td></tr>
        </tbody>
    </table>

    <?php if ($c['rows_retrieved'] > 0 && ($c['rows_retrieved'] - $accountedFor) !== (int)$c['year_bucket_entries']): ?>
        <div style="padding:10px;border:1px solid #d9534f;background:#fdf3f2;color:#a94442;margin-bottom:8px;">
            Rows retrieved minus the deductions above does not equal the entries kept.
            That means rows are being lost somewhere unaccounted for &mdash; worth investigating.
        </div>
    <?php endif; ?>

    <p style="max-width:60em;color:#555;">
        <strong>Comparing against FlightTracker:</strong> match
        <em>unique publications</em> against the number of citation instances for this scholar in the
        source cohorts. If the source has more, the difference should be fully explained by the
        "no PMID" and "no usable date" lines above. Note the survey itself displays fewer than this,
        because each section only offers publications from that service year onward.
    </p>

    <?php if (!empty($summary['per_cohort'])): ?>
        <table class="dataTable cell-border no-footer" style="border-collapse:collapse;margin:12px 0;">
            <thead><tr>
                <th style="text-align:left;padding:6px;">Cohort</th>
                <th style="text-align:left;padding:6px;">Source</th>
                <th style="text-align:right;padding:6px;">Rows</th>
                <th style="text-align:right;padding:6px;">New publications</th>
            </tr></thead>
            <tbody>
            <?php foreach ($summary['per_cohort'] as $pc): ?>
                <tr style="background:<?= $pc['source'] === 'failed' ? '#fdf3f2' : 'transparent' ?>;">
                    <td style="padding:6px;"><?= (int)$pc['cohort'] ?></td>
                    <td style="padding:6px;"><?= htmlspecialchars((string)$pc['source']) ?></td>
                    <td style="padding:6px;text-align:right;"><?= $pc['rows_retrieved'] === null ? '&mdash;' : (int)$pc['rows_retrieved'] ?></td>
                    <td style="padding:6px;text-align:right;"><?= $pc['new_publications'] === null ? '&mdash;' : (int)$pc['new_publications'] ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <p style="color:#555;max-width:60em;">
            "New publications" counts only PMIDs not already contributed by an earlier cohort, so the
            column sums to the unique total. A cohort showing rows but zero new publications is
            entirely overlapping with ones already counted.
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
                    <td style="padding:6px;vertical-align:top;"><?= (int)$row['cohort'] ?></td>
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
                        <?php if (!empty($row['citations_by_year'])): ?>
                            <?php foreach ($row['citations_by_year'] as $year => $count): ?>
                                <?= htmlspecialchars((string)$year) ?>: <?= (int)$count ?><br>
                            <?php endforeach; ?>
                        <?php else: ?>
                            &mdash;
                        <?php endif; ?>
                    </td>
                </tr>
                <?php if (!empty($row['error'])): ?>
                    <tr style="background:#fdf3f2;">
                        <td colspan="7" style="padding:6px;color:#a94442;">
                            <strong>Error:</strong> <?= htmlspecialchars($row['error']) ?>
                        </td>
                    </tr>
                <?php endif; ?>
            <?php endforeach; ?>
            </tbody>
        </table>

        <p style="margin-top:16px;max-width:60em;color:#555;">
            <strong>Reading this:</strong> zero matching records means the ID was not found in that
            cohort's <code>identifier_userid</code> field. Matching records but zero citation rows
            means the scholar exists there but has no citation instances. Citation rows but nothing
            under "by year" means the citations have neither a usable <code>citation_date</code> nor
            <code>citation_year</code>.
        </p>
    <?php endif; ?>
<?php endif; ?>
