const ExternalModules = window.ExternalModules || {};

const all_records = {}; // Stores all citation data grouped by user and year
const selections = {}; // Stores user selections until the end so that they can be saved into the DB as one string with formatting for readability

/*
 * Toggle a citation in/out of the selection list for a given textarea.
 * `value` is the full citation string -- this is what ultimately gets written
 * into the paragraph field (tab separated) and parsed by the custom CSV export,
 * so the stored format is unchanged from previous versions.
 */
function insertChoice(value, textarea_id) {
    const selected = selections[textarea_id] || (selections[textarea_id] = []);

    const index = selected.findIndex(id => id === value); // find index, returns -1 if not in the array

    // If -1, then the element is not there, if it is g.t. we want to remove the element at that index
    if (index > -1) {
        selected.splice(index, 1);
    }
    else {
        selected.push(value);
    }

    selections[textarea_id] = selected;
}

function setValues() {
    for (const [key, value] of Object.entries(selections)) {
        const field = document.getElementById(key);
        // Only write to real form inputs -- guards against an id collision with a
        // display <div>, which would silently drop the user's selections.
        if (field && typeof field.value === 'string') {
            field.value = value.join('\t');
        }
    }
}

document.addEventListener('DOMContentLoaded', async function () {
    let textAreas = document.getElementsByTagName('textarea');
    for(let i=0; i<textAreas.length; i++) {
        if (textAreas[i].name.includes('supported_pubs')) {
            textAreas[i].classList.add("@HIDDEN");
        }
    }

    let divs = document.getElementsByTagName('div');
    for(let i=0; i<divs.length; i++) {
        if (divs[i].id.includes('-expand')) {
            divs[i].classList.add("@HIDDEN");
        }
    }

    const config = window.pubValidator || {};

    /*
     * A best-effort identifier read off the page. The server resolves the user
     * from the survey record and only falls back to this, so it is a hint rather
     * than something the endpoint trusts. Prefer the hidden identifier field --
     * reading its value is far more reliable than scraping the first field label,
     * which breaks the moment a descriptive field or section header is added
     * above it.
     */
    const findUserId = () => {
        const names = [config.identifierField, 'linkblue', 'identifier_userid', 'userid']
            .filter(Boolean)
            .map(n => `input[name="${n}"]`)
            .join(', ');

        const input = document.querySelector(names);
        if (input && input.value && input.value.trim() !== '') {
            return input.value.trim();
        }

        const userid_div = document.querySelector('div[data-mlm-type="label"]');
        return userid_div ? userid_div.textContent.trim() : null;
    };

    // Add loading overlay
    const loadingOverlay = document.createElement("div");
    loadingOverlay.id = "loading-overlay";
    loadingOverlay.innerHTML = `
        <div style="
            position: fixed;
            top: 0; left: 0; right: 0; bottom: 0;
            background: rgba(255,255,255,0.8);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.2em;
            z-index: 9999;">
            <div class="spinner" style="
                border: 6px solid #f3f3f3;
                border-top: 6px solid #3498db;
                border-radius: 50%;
                width: 40px;
                height: 40px;
                animation: spin 1s linear infinite;">
            </div>
            <span style="margin-left: 10px;">Loading citations...</span>
        </div>
    `;
    document.body.appendChild(loadingOverlay);

    // Inject spinner animation
    const spinnerStyle = document.createElement("style");
    spinnerStyle.textContent = `
    @keyframes spin {
    0% { transform: rotate(0deg); }
    100% { transform: rotate(360deg); }
    }`;
    document.head.appendChild(spinnerStyle);

    // Surface a problem to the user instead of leaving them with an empty form
    const insertAboveFirstRow = (el) => {
        const anchor = document.querySelector('tr[id^="supported_pubs_"]') || document.body;
        (anchor.parentNode || document.body).insertBefore(el, anchor);
    };

    const showNotice = (message) => {
        const notice = document.createElement('div');
        notice.className = 'pubval-notice';
        notice.style.cssText = 'margin:10px 0;padding:10px;border:1px solid #d9534f;background:#fdf3f2;color:#a94442;';
        notice.textContent = message;
        insertAboveFirstRow(notice);
    };

    const showSummary = (message) => {
        const summary = document.createElement('div');
        summary.className = 'pubval-summary';
        summary.style.cssText = 'margin:10px 0;padding:10px;border:1px solid #b8daff;background:#f2f8ff;color:#20456b;';
        summary.textContent = message;
        insertAboveFirstRow(summary);
    };

    /*
     * Ask the server for this user's citations. The API tokens, the per-cohort
     * calls, the EAV flattening and the year grouping all live in PHP now --
     * previously the tokens were printed into this page and any respondent could
     * read them out of the page source.
     */
        const loadCitations = () => {
            const payload = { userid: findUserId() };

            /*
             * Preferred: this module's own JS object, published by
             * initializeJavascriptModuleObject() in the redcap_survey_page hook.
             * Survey pages don't load the EM framework JS on their own, so without
             * that call the global ExternalModules.ajax simply doesn't exist.
             */
            const moduleObject = config.module
                || (window.ExternalModules
                    && ExternalModules.UKModules
                    && ExternalModules.UKModules.PublicationValidator);

            if (moduleObject && typeof moduleObject.ajax === 'function') {
                return moduleObject.ajax('get-citations', payload);
            }

            // Fall back to the global helper on framework versions that expose it
            if (window.ExternalModules && typeof ExternalModules.ajax === 'function') {
                return ExternalModules.ajax('get-citations', payload);
            }

            return Promise.reject(new Error(
                'The External Modules JS framework is not available on this survey page. ' +
                'Check that initializeJavascriptModuleObject() runs in redcap_survey_page ' +
                'and that get-citations is listed under no-auth-ajax-actions.'
            ));
        };

        try {
            const data = await loadCitations();

            if (data && data.error) {
                throw new Error(data.error);
            }

            const grouped_by_year = (data && data.citations) || {};
            const failedCohorts = (data && data.failed_cohorts) || 0;
            const totalCohorts = (data && data.total_cohorts) || 0;
            const coverage = (data && data.cohort_coverage) || null;

            /*
             * A cohort where this user's ID was not found returns no rows at all,
             * so none of the reconciliation counts below can register it. Logged
             * separately for QA; the respondent is not shown this, since there is
             * nothing they can act on and a reachable cohort is not an error.
             */
            if (coverage && coverage.no_matching_records > 0) {
                console.warn(
                    `Publication Validator: ${coverage.no_matching_records} of ${coverage.total} ` +
                    `cohorts did not match this user's ID. Publications held only in those cohorts ` +
                    `are missing from the total and are not reflected in any count below.`
                );
            }

            if (failedCohorts > 0) {
                showNotice(
                    `${failedCohorts} of ${totalCohorts} publication sources could not be reached. ` +
                    `The list below may be incomplete -- please contact CCTS before submitting.`
                );

                // Only present when debug_diagnostics is enabled in module config
                if (Array.isArray(data.diagnostics)) {
                    data.diagnostics.forEach(d => console.error('Publication Validator:', d));
                }
            }

            // PMIDs rendered per row, used for the reconciliation counts below
            const rowCounts = {};

            // Generate the checkboxes
            document.querySelectorAll('tr[id^="supported_pubs_"]').forEach(row => {
                let row_id_base = row.id.split('-')[0];
                const textarea = document.getElementById(row_id_base);
                if (!textarea) return;

                let row_year = row_id_base.split('_').pop();
                selections[row_id_base] = [];

                const dataCell = row.querySelector('td.data'); // Simplified selector for better compatibility

                if (dataCell) {
                    const addedPmidsInThisRow = new Set(); // Track PMIDs for this specific row
                    rowCounts[row_id_base] = addedPmidsInThisRow;

                    const pubs_container = document.createElement('div');
                    // Must not reuse row_id_base -- that is the textarea's id, and the
                    // duplicate meant setValues() could write to this div instead.
                    pubs_container.id = `${row_id_base}_pubs`;
                    pubs_container.classList.add('pubs_container');

                    Object.entries(grouped_by_year).forEach(([year, citations]) => {
                        if (parseInt(year) >= parseInt(row_year)) {
                            citations.forEach(citation => {
                                const pmid = citation.pmid;

                                // The server substitutes a placeholder when a citation has no
                                // full text. This used to be read blindly, and a missing value
                                // threw here and aborted the entire render, leaving the user
                                // with zero citations and a spinner that never went away.
                                const displayText = (citation.citation || '').trim()
                                    || `PMID ${pmid} (citation text unavailable)`;

                                // Skip if we already added this PMID to this specific row
                                if (addedPmidsInThisRow.has(pmid)) return;
                                addedPmidsInThisRow.add(pmid);

                                const inputId = `${row_id_base}_pub_${pmid}`;

                                const customElement = document.createElement('div');
                                customElement.id = `${row_id_base}_wrap_${pmid}`;

                                /*
                                 * Built with DOM APIs rather than an innerHTML template. The old
                                 * version interpolated the raw citation into id="..." and an inline
                                 * onclick, so any citation containing a double quote broke out of
                                 * the attribute and mangled the entry.
                                 */
                                const checkbox = document.createElement('input');
                                checkbox.type = 'checkbox';
                                checkbox.id = inputId;
                                checkbox.style.marginRight = '5px';
                                checkbox.addEventListener('click', function () {
                                    // Store the citation text, matching the previous saved format
                                    insertChoice(displayText, row_id_base);
                                });

                                const label = document.createElement('label');
                                label.className = 'mc';
                                label.setAttribute('for', inputId);

                                const link = document.createElement('a');
                                link.href = `https://pubmed.ncbi.nlm.nih.gov/${encodeURIComponent(pmid)}`;
                                link.target = '_blank';
                                link.textContent = pmid;

                                label.appendChild(document.createTextNode('PMID: '));
                                label.appendChild(link);
                                label.appendChild(document.createTextNode(` (${year})`));

                                const para = document.createElement('p');
                                para.className = 'citation';
                                para.dataset.full = displayText;

                                if (displayText.length > 400) {
                                    para.textContent = displayText.slice(0, 400) + '...';
                                    const toggle = document.createElement('span');
                                    toggle.className = 'toggle';
                                    toggle.style.zIndex = '9999';
                                    toggle.textContent = ' more';
                                    para.appendChild(toggle);
                                } else {
                                    para.textContent = displayText;
                                }

                                label.appendChild(para);

                                customElement.appendChild(checkbox);
                                customElement.appendChild(label);
                                customElement.appendChild(document.createElement('hr'));

                                pubs_container.appendChild(customElement);
                            });
                        }
                    });

                    // Append once, not once per citation
                    dataCell.appendChild(pubs_container);

                    if (addedPmidsInThisRow.size === 0) {
                        const empty = document.createElement('p');
                        empty.className = 'no-pubs';
                        empty.textContent = `No publications from ${row_year} or later were found for this user.`;
                        pubs_container.appendChild(empty);
                    } else {
                        const rowCount = document.createElement('p');
                        rowCount.className = 'pubs-row-count';
                        rowCount.style.cssText = 'margin:0 0 8px 0;font-weight:bold;';
                        rowCount.textContent =
                            `${addedPmidsInThisRow.size} publication${addedPmidsInThisRow.size === 1 ? '' : 's'} `
                            + `from ${row_year} onward.`;
                        pubs_container.insertBefore(rowCount, pubs_container.firstChild);
                    }
                }
            });


            /*
             * Reconciliation counts.
             *
             * "Retrieved" is every distinct publication the module collected across
             * all cohorts -- that is the figure to compare against FlightTracker.
             * "Displayed" is lower by design, because each section only lists
             * publications from that service year onward.
             */
            const counts = (data && data.counts) || {};
            const retrieved = counts.unique_publications || 0;

            const displayedPmids = new Set();
            Object.values(rowCounts).forEach(set => set.forEach(p => displayedPmids.add(p)));

            const summary = {
                rows_retrieved: counts.rows_retrieved || 0,
                unique_publications_retrieved: retrieved,
                distinct_publications_displayed: displayedPmids.size,
                displayed_per_section: Object.fromEntries(
                    Object.entries(rowCounts).map(([k, v]) => [k, v.size])
                ),
                dropped_no_pmid: counts.dropped_no_pmid || 0,
                dropped_no_year: counts.dropped_no_year || 0,
                dropped_no_year_unique: counts.dropped_no_year_unique || 0,
                duplicates_collapsed: counts.duplicates_collapsed || 0,
                cross_year_duplicates: counts.cross_year_duplicates || 0,
                missing_citation_text: counts.missing_citation_text || 0,
                // Zero unless the row accounting itself has drifted. It cannot
                // detect rows that were never fetched -- coverage does that.
                unaccounted: counts.unaccounted || 0,
                cohorts_total: totalCohorts,
                cohorts_failed: failedCohorts,
                cohort_coverage: coverage,
                per_cohort: (data && data.per_cohort) || []
            };

            // Exposed for QA: inspect window.pubValidatorCounts in the console
            window.pubValidatorCounts = summary;

            console.log('Publication Validator - retrieval counts', summary);
            if (summary.per_cohort.length) {
                console.table(summary.per_cohort);
            }

            if (retrieved > 0) {
                let text = `Found ${retrieved} publication${retrieved === 1 ? '' : 's'} for you`
                    + ` across ${totalCohorts} source${totalCohorts === 1 ? '' : 's'}.`
                    + ` Each section below lists only those published in that service year or later,`
                    + ` so the counts per section will be smaller.`;

                if (summary.dropped_no_year_unique > 0) {
                    text += ` ${summary.dropped_no_year_unique} could not be shown because they have`
                        + ` no publication date on record.`;
                }

                showSummary(text);
            }

            // Select the button using its attributes (e.g., `name` or `class`)
            const submitButton = document.querySelector('button[name="submit-btn-saverecord"]');

            if (submitButton) {
                // Add extra functionality without overwriting the existing `onclick`
                const existingOnclick = submitButton.getAttribute('onclick');
                const newOnclick = `
            setValues();
        ` + existingOnclick;
                submitButton.setAttribute('onclick', newOnclick);
            }

        } catch (error) {
            console.error('Error fetching data:', error);
            showNotice(
                'We were unable to load your publications. Please contact CCTS rather than ' +
                'submitting an empty form.'
            );
        } finally {
            // Always clear the overlay -- a thrown error used to leave the spinner up forever
            const overlay = document.getElementById("loading-overlay");
            if (overlay) overlay.remove();
        }
});

document.addEventListener("click", function(e) {
    if (!e.target.classList.contains("toggle")) return;

    // STOP the click from bubbling up to the <label> and triggering the checkbox
    e.preventDefault();
    e.stopPropagation();

    const p = e.target.closest(".citation");
    const full = p.dataset.full;

    const isMore = e.target.textContent.trim() === "more";

    p.textContent = isMore ? full : full.slice(0, 400) + '...';

    const toggle = document.createElement('span');
    toggle.className = 'toggle';
    toggle.style.zIndex = '9999';
    toggle.textContent = isMore ? ' less' : ' more';
    p.appendChild(toggle);
});
