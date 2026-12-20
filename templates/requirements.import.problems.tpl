{* The summary of the preview or the result and the rows with errors, grouped by what is wrong with
   them, so that a name missing from the organization is listed once with all its rows. *}
<div class="alert {if $hasErrors}alert-warning{else}alert-info{/if}" role="alert">
    <i class="bi {if $hasErrors}bi-exclamation-triangle-fill{else}bi-info-circle-fill{/if}"></i> {$summary}
</div>

{if !$hasRows}
    <div class="alert alert-info" role="alert">
        <i class="bi bi-info-circle-fill"></i> {$messageNoData}
    </div>
{/if}

{function name=importMember}
    <a href="{$member.url}" target="_blank">{$member.name}</a>{if $member.membership neq ''} <span class="text-muted">({$member.membership})</span>{/if}
{/function}
{function name=importColumns}
    {foreach $columns as $column}
        <li>{$column.column} "{$column.value}" &rarr; {if $column.member}{call name=importMember member=$column.member}{/if}</li>
    {/foreach}
{/function}
{function name=importRowLabel}
    {$l10n->get('PLG_REQUIREMENTS_IMPORT_ROW_NUMBER', array($where.row))}{if $where.title neq '' or $where.begin neq ''}:
    {$where.title}{if $where.title neq '' and $where.begin neq ''}, {/if}{$where.begin}{/if}
{/function}
{function name=importRowList}
    {foreach $rows as $where}
        <li>{call name=importRowLabel where=$where}</li>
    {/foreach}
{/function}

{if $problemCount > 0}
    <div class="card border-danger mb-4" id="adm_requirements_import_problems">
        <div class="card-header bg-danger-subtle d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span><i class="bi bi-exclamation-octagon-fill text-danger"></i>
                {$l10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEMS', array($problemCount))}</span>
            {if $downloadUrl neq ''}
                <a class="btn btn-sm btn-outline-secondary" href="{$downloadUrl}">
                    <i class="bi bi-download"></i> {$l10n->get('PLG_REQUIREMENTS_IMPORT_DOWNLOAD_PROBLEMS')}
                </a>
            {/if}
        </div>
        <div class="card-body">
            {if $problems.notFound|@count > 0}
                <h5>{$l10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEMS_NOT_FOUND', array($problems.notFound|@count))}</h5>
                <p class="text-muted small">{$l10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEMS_NOT_FOUND_HINT')}</p>
                <ul>
                    {foreach $problems.notFound as $entry}
                        <li class="mb-2"><strong>{$entry.name}</strong>
                            {if $entry.members|@count > 0}
                                <div class="small">{$l10n->get('PLG_REQUIREMENTS_IMPORT_SIMILAR')}
                                    {foreach $entry.members as $member}{call name=importMember member=$member}{if !$member@last}; {/if}{/foreach}
                                </div>
                            {/if}
                            <ul class="small">{call name=importRowList rows=$entry.rows}</ul>
                        </li>
                    {/foreach}
                </ul>
            {/if}

            {if $problems.ambiguous|@count > 0}
                <h5>{$l10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEMS_AMBIGUOUS', array($problems.ambiguous|@count))}</h5>
                <p class="text-muted small">{$l10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEMS_AMBIGUOUS_HINT')}</p>
                <ul>
                    {foreach $problems.ambiguous as $entry}
                        <li class="mb-2"><strong>{$entry.name}</strong>
                            <div class="small">{$l10n->get('PLG_REQUIREMENTS_IMPORT_CANDIDATES')}
                                {foreach $entry.members as $member}{call name=importMember member=$member}{if !$member@last}; {/if}{/foreach}
                            </div>
                            <ul class="small">{call name=importRowList rows=$entry.rows}</ul>
                        </li>
                    {/foreach}
                </ul>
            {/if}

            {if $problems.conflicts|@count > 0}
                <h5>{$l10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEMS_CONFLICT', array($problems.conflicts|@count))}</h5>
                <p class="text-muted small">{$l10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEMS_CONFLICT_HINT')}</p>
                <ul>
                    {foreach $problems.conflicts as $entry}
                        <li class="mb-2">{call name=importRowLabel where=$entry}
                            <ul class="small">{call name=importColumns columns=$entry.columns}</ul>
                        </li>
                    {/foreach}
                </ul>
            {/if}

            {if $problems.other|@count > 0}
                <h5>{$l10n->get('PLG_REQUIREMENTS_IMPORT_PROBLEMS_OTHER', array($problems.other|@count))}</h5>
                <ul>
                    {foreach $problems.other as $entry}
                        <li class="mb-2">{$entry.message}
                            <ul class="small">{call name=importRowList rows=$entry.rows}</ul>
                        </li>
                    {/foreach}
                </ul>
            {/if}

        </div>
    </div>
{/if}
