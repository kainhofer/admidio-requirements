{* The rows of the preview and of the result that did not fail, in sections that open on demand:
   those whose member should be checked, the skipped ones, and those that are (or would be)
   imported. The rows with errors are listed by requirements.import.problems.tpl. *}
{foreach $sections as $section}
    <details class="card mb-3" id="{$section.id}"{if $section.open} open{/if}>
        <summary class="card-header">{$section.title}</summary>
        <div class="table-responsive">
            <table class="table table-condensed table-hover mb-0">
                <thead>
                    <tr>
                        <th>{$l10n->get('SYS_ROW')}</th>
                        <th>{$l10n->get('SYS_MEMBER')}</th>
                        <th style="min-width: 20rem;">{$l10n->get('PLG_REQUIREMENTS_ACTIVITY')}</th>
                        <th>{$l10n->get('PLG_REQUIREMENTS_CREDITS_CLAIMED')}</th>
                        <th>{$l10n->get('SYS_MESSAGE')}</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach $section.rows as $row}
                        <tr class="{if $row.status eq 'skip'}table-warning{elseif $row.status eq 'update' or $row.status eq 'updated'}table-info{/if}">
                            <td>{$row.row}</td>
                            <td class="text-nowrap">{$row.member}</td>
                            <td>
                                {if $row.url neq ''}<a href="{$row.url}">{$row.title}</a>{else}{$row.title}{/if}
                                <span class="text-muted text-nowrap">({$row.begin})</span>
                            </td>
                            <td class="text-nowrap">
                                {$row.credits}
                                {if $row.certificateCount > 0}
                                    {* A click shows the file names as text, so they can be read and copied. *}
                                    <details class="d-inline-block ms-1">
                                        <summary class="d-inline" style="cursor: pointer;" title="{$l10n->get('PLG_REQUIREMENTS_FILES')}"><i class="bi bi-paperclip"></i>{if $row.certificateCount > 1}{$row.certificateCount}{/if}</summary>
                                        {foreach $row.certificates as $certificate}<div class="small user-select-all text-wrap">{$certificate}</div>{/foreach}
                                    </details>
                                {/if}
                            </td>
                            <td>
                                {if $row.statusText neq ''}<div>{$row.statusText}</div>{/if}
                                {foreach $row.messages as $message}
                                    <div>{$message}</div>
                                {/foreach}
                            </td>
                        </tr>
                    {/foreach}
                </tbody>
            </table>
        </div>
        {if $section.truncated neq ''}
            <p class="text-muted m-2">{$section.truncated}</p>
        {/if}
    </details>
{/foreach}
