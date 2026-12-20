{* The summary of the preview or the result and the rows with errors, grouped by what is wrong with
   them, so that a name missing from the organization is listed once with all its rows. On the
   preview it is the template of the form that assigns a member by hand to a row that failed on its
   member ($assignable): each such row then has a select box with the members suggested for it. *}
{* The preview says that nothing is saved yet and what to check, the result whether the import saved
   anything. Both then give the counts of the summary. *}
{if $written}
    <div class="alert {if $saved}alert-success{else}alert-warning{/if}" role="alert">
        <i class="bi {if $saved}bi-check-circle-fill{else}bi-exclamation-triangle-fill{/if}"></i>
        <strong>{if $saved}{$l10n->get('PLG_REQUIREMENTS_IMPORT_DONE')}{else}{$l10n->get('PLG_REQUIREMENTS_IMPORT_DONE_NOTHING')}{/if}</strong>
        <div>{$summary}</div>
    </div>
{else}
    <div class="alert alert-info" role="alert">
        <i class="bi bi-eye-fill"></i>
        <strong>{if $canImport}{$l10n->get('PLG_REQUIREMENTS_IMPORT_REVIEW')}{else}{$l10n->get('PLG_REQUIREMENTS_IMPORT_REVIEW_NOTHING')}{/if}</strong>
        <div>{$summary}</div>
    </div>
{/if}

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
{function name=importAssign}
    {if $assignable and isset($elements["assign_`$where.row`"])}
        {$select = $elements["assign_`$where.row`"]}
        <div class="mt-1">
            <select id="{$select.id}" name="{$select.id}" class="form-select form-select-sm d-inline-block w-auto mw-100"
                aria-label="{$select.label|escape}">
                {foreach $select.values as $option}
                    <option value="{$option.id|escape}">{$option.value|escape}</option>
                {/foreach}
            </select>
        </div>
    {/if}
{/function}
{function name=importRowList}
    {foreach $rows as $where}
        <li>{call name=importRowLabel where=$where}
            {if $where.others|@count > 0}<ul>{call name=importColumns columns=$where.others}</ul>{/if}
            {call name=importAssign where=$where}
        </li>
    {/foreach}
{/function}

{if $problemCount > 0}
    {if $assignable}
        <form {foreach $attributes as $attribute}{$attribute@key}="{$attribute}" {/foreach}>
        {include 'sys-template-parts/form.input.tpl' data=$elements['adm_csrf_token']}
    {/if}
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
            {if $assignable}
                <p class="small">{$l10n->get('PLG_REQUIREMENTS_IMPORT_ASSIGN_HELP')}</p>
            {/if}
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
                            {call name=importAssign where=$entry}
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

            {if $assignable}
                <div class="form-alert" style="display: none;">&nbsp;</div>
                {include 'sys-template-parts/form.button.tpl' data=$elements['adm_button_assign']}
            {/if}
        </div>
    </div>
    {if $assignable}
        </form>
    {/if}
{/if}
