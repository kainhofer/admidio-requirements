<style>
    .adm-req-overview .card-header .adm-req-collapse-icon { display: inline-block; transition: transform .2s; }
    .adm-req-overview .card-header.collapsed .adm-req-collapse-icon { transform: rotate(-90deg); }
    {* Grouped rows sit one step in from their heading, whichever column happens to come first. *}
    #adm_req_activities_table.adm-req-grouped > tbody > tr:not(.admidio-group-heading) > td:first-child { padding-left: 2rem; }
    {* The page length control of DataTables, moved into the toolbar: keep "Show [25] entries" on one line. *}
    #adm_req_toolbar .dt-length { flex: 0 0 auto; white-space: nowrap; }
    #adm_req_toolbar .dt-length label { display: inline-flex; align-items: center; gap: .5rem; margin: 0; font-weight: 400; white-space: nowrap; }
    #adm_req_toolbar .dt-length select { display: inline-block; width: auto; }
    .adm-req-dropzone { min-width: 3rem; min-height: 1.75rem; border: 1px dashed transparent; border-radius: .25rem; }
    .adm-req-dropzone-over { border-color: var(--bs-primary); background: var(--bs-primary-bg-subtle); }
    .adm-req-dropzone-busy { opacity: .5; }
    {* Bootstrap paints cells from --bs-table-bg, so the variable is set rather than background-color. *}
    #adm_req_activities_table > tbody > tr.admidio-group-heading { --bs-table-bg: lightgray; }
</style>

{if $reviewAgenda|@count gt 0}
    <div class="card admidio-field-group mb-3" id="adm_req_review_agenda">
        <div class="card-header"><i class="bi bi-clipboard-check"></i> {$l10n->get('PLG_REQUIREMENTS_REVIEWS')}</div>
        <ul class="list-group list-group-flush">
            {foreach $reviewAgenda as $item}
                <li class="list-group-item d-flex flex-wrap justify-content-between align-items-center gap-2" id="{$item.id}">
                    <div>
                        <span class="badge {$item.statusClass}">{$item.statusText}</span>
                        {$item.label nofilter}
                        {if $item.due}<span class="small {if $item.overdue}text-danger fw-bold{else}text-body-secondary{/if}">{$l10n->get('PLG_REQUIREMENTS_REVIEW_DUE_BY', [$item.due])}</span>{/if}
                        {if $item.message}<div class="small text-body-secondary"><i class="bi bi-chat-left-text"></i> {$item.message nofilter}</div>{/if}
                    </div>
                    <div class="text-nowrap">
                        {foreach $item.actions as $action}
                            {if isset($action.dataHref)}
                                <a class="btn btn-sm btn-outline-secondary admidio-messagebox" href="javascript:void(0);" data-buttons="yes-no"
                                   data-message="{$action.confirm}" data-href="{$action.dataHref}"><i class="bi {$action.icon}"></i> {$action.label}</a>
                            {else}
                                <a class="btn btn-sm btn-primary" href="{$action.url}"><i class="bi {$action.icon}"></i> {$action.label}</a>
                            {/if}
                        {/foreach}
                    </div>
                </li>
            {/foreach}
        </ul>
    </div>
{/if}

{if $overview|@count eq 0 and $overviewHint}
    <div class="card admidio-field-group mb-3">
        <div class="card-header">{if $overviewMember}{$l10n->get('PLG_REQUIREMENTS_OVERVIEW_HEADLINE_OF', [$overviewMember])}{else}{$l10n->get('PLG_REQUIREMENTS_OVERVIEW_HEADLINE')}{/if}</div>
        <div class="card-body"><p class="text-muted mb-0">{$overviewHint}</p></div>
    </div>
{/if}

{if $overview|@count gt 0}
    <div class="card admidio-field-group adm-req-overview mb-3">
        <div class="card-header" id="adm_req_overview_header" role="button" data-bs-toggle="collapse"
             data-bs-target="#adm_req_overview_body" aria-expanded="true" aria-controls="adm_req_overview_body">
            <i class="bi bi-chevron-down adm-req-collapse-icon"></i> {if $overviewMember}{$l10n->get('PLG_REQUIREMENTS_OVERVIEW_HEADLINE_OF', [$overviewMember])}{else}{$l10n->get('PLG_REQUIREMENTS_OVERVIEW_HEADLINE')}{/if}
        </div>
        <div class="collapse show" id="adm_req_overview_body"><div class="card-body">
            {include 'requirements.overview.bars.tpl'}
            {if $overviewEarlierUrl or $overviewLaterUrl}
                <div class="d-flex justify-content-between mt-2">
                    <div>{if $overviewEarlierUrl}<a class="btn btn-sm btn-secondary" href="{$overviewEarlierUrl}"><i class="bi bi-chevron-left"></i> {$l10n->get('PLG_REQUIREMENTS_OVERVIEW_EARLIER')}</a>{/if}</div>
                    <div>{if $overviewLaterUrl}<a class="btn btn-sm btn-secondary" href="{$overviewLaterUrl}">{$l10n->get('PLG_REQUIREMENTS_OVERVIEW_LATER')} <i class="bi bi-chevron-right"></i></a>{/if}</div>
                </div>
            {/if}
        </div></div>
    </div>
    <script>
        {* Remember whether the overview was folded away; it is open for a viewer who never chose. *}
        (function () {
            var key = "admReqOverviewCollapsed";
            var body = document.getElementById("adm_req_overview_body");
            var header = document.getElementById("adm_req_overview_header");
            try {
                if (window.localStorage.getItem(key) === "1") {
                    body.classList.remove("show");
                    header.classList.add("collapsed");
                    header.setAttribute("aria-expanded", "false");
                }
            } catch (e) { }
            body.addEventListener("hidden.bs.collapse", function () {
                try { window.localStorage.setItem(key, "1"); } catch (e) { }
            });
            body.addEventListener("shown.bs.collapse", function () {
                try { window.localStorage.removeItem(key); } catch (e) { }
            });
        })();
    </script>
{/if}

<div class="card admidio-field-group mb-3">
    <div class="card-body">
        <form id="adm_req_filter" class="row g-2 align-items-end">
            {if $mayChooseMember}
                <div class="col-sm-6 col-lg">
                    <label class="form-label small mb-1" for="adm_req_member">{$l10n->get('SYS_MEMBER')}</label>
                    <select id="adm_req_member" class="form-select">
                        <option value="" {if $memberValue === ''}selected{/if}>{$l10n->get('PLG_REQUIREMENTS_MY_ACTIVITIES')}</option>
                        <option value="all" {if $memberValue === 'all'}selected{/if}>{$l10n->get('PLG_REQUIREMENTS_ALL_MEMBERS')}</option>
                        {foreach $memberOptions as $m}
                            <option value="{$m.value}" {if $m.selected}selected{/if}>{$m.name nofilter}</option>
                        {/foreach}
                    </select>
                </div>
            {/if}
            <div class="col-sm-6 col-lg">
                <label class="form-label small mb-1" for="adm_req_requirement">{$l10n->get('PLG_REQUIREMENTS_REQUIREMENT_TYPE')}</label>
                <select id="adm_req_requirement" class="form-select">
                    <option value="">{$l10n->get('PLG_REQUIREMENTS_ALL_REQUIREMENTS')}</option>
                    {foreach $typeOptions as $t}
                        <option value="{$t.uuid}" {if $t.selected}selected{/if}>{if $t.isPart}&nbsp;&nbsp;&nbsp;&nbsp;&#8627;&nbsp;{/if}{$t.name nofilter}</option>
                    {/foreach}
                </select>
            </div>
            <div class="col-sm-6 col-lg">
                <label class="form-label small mb-1" for="adm_req_provider">{$l10n->get('PLG_REQUIREMENTS_PROVIDER')}</label>
                <select id="adm_req_provider" class="form-select">
                    <option value="">{$l10n->get('PLG_REQUIREMENTS_ALL_PROVIDERS')}</option>
                    {foreach $providerOptions as $p}
                        <option value="{$p.uuid}">{$p.name nofilter}</option>
                    {/foreach}
                </select>
            </div>
            <div class="col-6 col-lg-auto">
                <label class="form-label small mb-1" for="adm_req_period_from">{$l10n->get('PLG_REQUIREMENTS_PERIOD_FROM')}</label>
                <select id="adm_req_period_from" class="form-select">
                    <option value="">&nbsp;</option>
                    {foreach $periodFromOptions as $o}<option value="{$o.value}"{if $o.selected} selected{/if}>{$o.label}</option>{/foreach}
                </select>
            </div>
            <div class="col-6 col-lg-auto">
                <label class="form-label small mb-1" for="adm_req_period_to">{$l10n->get('PLG_REQUIREMENTS_PERIOD_TO')}</label>
                <select id="adm_req_period_to" class="form-select">
                    <option value="">&nbsp;</option>
                    {foreach $periodToOptions as $o}<option value="{$o.value}"{if $o.selected} selected{/if}>{$o.label}</option>{/foreach}
                </select>
            </div>
            <div class="col-sm-12 col-lg">
                <label class="form-label small mb-1" for="adm_req_query">{$l10n->get('PLG_REQUIREMENTS_SEARCH')}</label>
                <input type="search" id="adm_req_query" value="{$query}" class="form-control" placeholder="{$searchPlaceholder}">
            </div>
            <div class="col-auto">
                <button type="button" id="adm_req_clear_filters" class="btn btn-secondary">
                    <i class="bi bi-x-circle"></i> {$l10n->get('PLG_REQUIREMENTS_CLEAR_FILTERS')}</button>
            </div>
        </form>
    </div>
</div>

<div id="adm_req_toolbar" class="d-flex flex-wrap align-items-center gap-2 mb-2">
    {* The page length control of the table is moved in here as the first item. *}
    <span class="ms-auto"></span>
    <label class="small" for="adm_req_group">{$l10n->get('PLG_REQUIREMENTS_GROUP_BY')}</label>
    <select id="adm_req_group" class="form-select form-select-sm w-auto">
        {foreach $groupOptions as $value => $label}
            <option value="{$value}">{$label}</option>
        {/foreach}
    </select>
    <span id="adm_req_granularity_wrap">
        <select id="adm_req_granularity" class="form-select form-select-sm w-auto" aria-label="{$l10n->get('PLG_REQUIREMENTS_GROUP_BY')}">
            {foreach $granularityOptions as $value => $label}
                <option value="{$value}">{$label}</option>
            {/foreach}
        </select>
    </span>
    <div class="dropdown">
        <button type="button" class="btn btn-sm btn-secondary dropdown-toggle" data-bs-toggle="dropdown"
                data-bs-auto-close="outside" aria-expanded="false">
            <i class="bi bi-layout-three-columns"></i> {$l10n->get('PLG_REQUIREMENTS_COLUMNS')}
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
            {foreach $columns as $c}
                <li><label class="dropdown-item">
                    <input type="checkbox" class="form-check-input me-2 adm-req-col-toggle" data-column="{$c.key}"> {$c.label}
                </label></li>
            {/foreach}
            <li><hr class="dropdown-divider"></li>
            <li><a class="dropdown-item" id="adm_req_view_reset" href="javascript:void(0);">
                <i class="bi bi-arrow-counterclockwise"></i> {$l10n->get('PLG_REQUIREMENTS_VIEW_RESET')}</a></li>
        </ul>
    </div>
    <div class="dropdown">
        <button type="button" class="btn btn-sm btn-secondary dropdown-toggle" data-bs-toggle="dropdown"
                aria-expanded="false">
            <i class="bi bi-download"></i> {$l10n->get('PLG_REQUIREMENTS_EXPORT')}
        </button>
        <ul class="dropdown-menu dropdown-menu-end">
            <li><a class="dropdown-item adm-req-export" href="javascript:void(0);">
                <i class="bi bi-file-earmark-spreadsheet"></i> {$l10n->get('PLG_REQUIREMENTS_EXPORT_SPREADSHEET')}</a></li>
            {if $filesEnabled}
            <li><a class="dropdown-item adm-req-export" href="javascript:void(0);" data-certificates="1">
                <i class="bi bi-file-earmark-zip"></i> {$l10n->get('PLG_REQUIREMENTS_EXPORT_WITH_CERTIFICATES')}</a></li>
            {/if}
            <li><a class="dropdown-item adm-req-export" href="javascript:void(0);" data-format="pdf">
                <i class="bi bi-file-earmark-pdf"></i> {$l10n->get('PLG_REQUIREMENTS_EXPORT_PDF')}</a></li>
        </ul>
    </div>
</div>

<div id="adm_req_drop_message" class="alert alert-danger d-none" role="alert"></div>
<table id="adm_req_activities_table" class="table table-condensed table-hover" style="width: 100%;">
    <thead>
        <tr>{foreach $columns as $c}<th>{$c.label}</th>{/foreach}<th>&nbsp;</th></tr>
    </thead>
</table>
