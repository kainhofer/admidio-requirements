<style>
    {* The core datetime field gives its date and time inputs fixed grid fractions, which on a narrow
       window squeeze them below the width of their own value. *}
    #rqa_begin_group .row > div, #rqa_end_group .row > div { flex: 0 0 auto; width: auto; }
    #rqa_begin, #rqa_end { min-width: 10rem; }
    #rqa_begin_time, #rqa_end_time { min-width: 7.5rem; }
</style>

<form {foreach $attributes as $attribute}{$attribute@key}="{$attribute}" {/foreach}>
    {if $readOnly}
        <div class="alert alert-info" role="alert">
            <i class="bi bi-lock-fill"></i> {if $lockedByReview}{$l10n->get('PLG_REQUIREMENTS_REVIEW_LOCKED')}{else}{$l10n->get('PLG_REQUIREMENTS_ACTIVITY_VIEW_ONLY')}{/if}
        </div>
    {else}
        <div class="admidio-form-required-notice"><span>{$l10n->get('SYS_REQUIRED_INPUT')}</span></div>
    {/if}

    {include 'sys-template-parts/form.input.tpl' data=$elements['adm_csrf_token']}

    <div class="card admidio-field-group">
        <div class="card-header">{$l10n->get('SYS_TITLE')}</div>
        <div class="card-body">
            {include 'sys-template-parts/form.input.tpl' data=$elements['rqa_title']}
            {include 'sys-template-parts/form.select.tpl' data=$elements['rqa_provider_id']}
            {include 'sys-template-parts/form.input.tpl' data=$elements['rqa_url']}
            {include 'sys-template-parts/form.multiline.tpl' data=$elements['rqa_location']}
            {include 'sys-template-parts/form.multiline.tpl' data=$elements['rqa_description']}
        </div>
    </div>

    <div class="card admidio-field-group">
        <div class="card-header">{$l10n->get('SYS_PERIOD')}</div>
        <div class="card-body">
            {include 'sys-template-parts/form.checkbox.tpl' data=$elements['rqa_full_day']}
            {include 'sys-template-parts/form.input.tpl' data=$elements['rqa_begin']}
            {include 'sys-template-parts/form.input.tpl' data=$elements['rqa_end']}
            {include 'sys-template-parts/form.input.tpl' data=$elements['rqa_attendance']}
            {include 'sys-template-parts/form.input.tpl' data=$elements['rqa_certificate_date']}
        </div>
    </div>

    {if $creditFields|@count gt 0}
        <div class="card admidio-field-group">
            <div class="card-header">{$l10n->get('PLG_REQUIREMENTS_ACTIVITY_CREDITS')}</div>
            <div class="card-body">
                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-2">
                        <thead>
                            <tr>
                                <th style="min-width: 10rem;">{$l10n->get('PLG_REQUIREMENTS_REQUIREMENT_TYPE')}</th>
                                <th style="min-width: 9rem;">{$l10n->get('PLG_REQUIREMENTS_CREDITED_PERIOD')}</th>
                                <th style="min-width: 7rem;">{$l10n->get('PLG_REQUIREMENTS_CREDITS_CLAIMED')}</th>
                                {if $showReview}<th style="min-width: 7rem;">{$l10n->get('PLG_REQUIREMENTS_CREDITS_ACCEPTED')}</th>
                                    <th style="min-width: 10rem;">{$l10n->get('PLG_REQUIREMENTS_REVIEW')}</th>{/if}
                            </tr>
                        </thead>
                        <tbody>
                            {foreach $creditFields as $cf}
                                <tr id="adm_req_credit_{$cf.typeId}" {if not $cf.shown}hidden{/if}{if $cf.isNew} data-new="1"{/if}{if $cf.parentId} data-parent="{$cf.parentId}"{/if}>
                                    {if $cf.parentId}
                                        <td class="ps-4"><i class="bi bi-arrow-return-right text-muted"></i> {$l10n->get('PLG_REQUIREMENTS_THEREOF_PART', [$cf.name]) nofilter}</td>
                                        <td class="text-muted small">{$l10n->get('PLG_REQUIREMENTS_PERIOD_OF_PARENT')}</td>
                                    {else}
                                    <td class="fw-bold">{$cf.name nofilter}</td>
                                    <td>
                                        {if $cf.kind eq 'year'}
                                            <input type="number" step="1" min="1900" max="{$cf.maxYear}" name="{$cf.periodId}" id="{$cf.periodId}"
                                                   value="{$cf.periodValue}" data-kind="year"
                                                   class="form-control form-control-sm adm-req-period"{if $readOnly} readonly disabled{/if}
                                                   placeholder="{$l10n->get('PLG_REQUIREMENTS_PERIOD_YEAR')}">
                                        {elseif $cf.kind eq 'quarter'}
                                            <div class="input-group input-group-sm">
                                                <input type="number" step="1" min="1900" max="{$cf.maxYear}" name="{$cf.periodId}" id="{$cf.periodId}"
                                                       value="{$cf.periodValue}" data-kind="quarter"
                                                       class="form-control adm-req-period"{if $readOnly} readonly disabled{/if}
                                                       placeholder="{$l10n->get('PLG_REQUIREMENTS_PERIOD_YEAR')}">
                                                <select name="{$cf.quarterId}" id="{$cf.quarterId}" class="form-select adm-req-period-quarter"{if $readOnly} readonly disabled{/if}>
                                                    {foreach [1,2,3,4] as $q}
                                                        <option value="{$q}" {if $cf.quarterValue eq $q}selected{/if}>Q{$q}</option>
                                                    {/foreach}
                                                </select>
                                            </div>
                                        {elseif $cf.kind eq 'month'}
                                            <input type="month" name="{$cf.periodId}" id="{$cf.periodId}" value="{$cf.periodValue}"
                                                   data-kind="month" class="form-control form-control-sm adm-req-period"{if $readOnly} readonly disabled{/if}>
                                        {elseif $cf.kind eq 'week'}
                                            <input type="week" name="{$cf.periodId}" id="{$cf.periodId}" value="{$cf.periodValue}"
                                                   data-kind="week" class="form-control form-control-sm adm-req-period"{if $readOnly} readonly disabled{/if}>
                                        {else}
                                            <input type="date" name="{$cf.periodId}" id="{$cf.periodId}" value="{$cf.periodValue}"
                                                   data-kind="date" class="form-control form-control-sm adm-req-period"{if $readOnly} readonly disabled{/if}>
                                        {/if}
                                    </td>
                                    {/if}
                                    <td>
                                        <input type="number" step="0.01" min="0" data-credit-step="0.5" name="{$cf.claimedId}" id="{$cf.claimedId}"
                                               value="{$cf.claimedValue}" class="form-control form-control-sm"{if $readOnly} readonly disabled{/if}>
                                    </td>
                                    {if $showReview}
                                        <td>{if $cf.acceptedValue neq ''}{$cf.acceptedValue}{else}&ndash;{/if}</td>
                                        <td>
                                            {if $cf.reviewStatusText}<span class="badge {$cf.reviewStatusClass}">{$cf.reviewStatusText}</span>{/if}
                                            {if $cf.reviewComment}<div class="small"><i class="bi bi-chat-left-text"></i> {$cf.reviewComment nofilter}</div>{/if}
                                            {if $cf.reviewChanged}<div class="small text-body-secondary">{$cf.reviewChanged}</div>{/if}
                                        </td>
                                    {/if}
                                </tr>
                            {/foreach}
                        </tbody>
                    </table>
                </div>

                {if $optionalCreditTypes|@count gt 0 and not $readOnly}
                    <div class="row g-2 align-items-end" id="adm_req_add_credit_wrap">
                        <div class="col-sm-8">
                            <label for="adm_req_add_credit" class="form-label small mb-1">{$l10n->get('PLG_REQUIREMENTS_ADD_CREDIT_TYPE')}</label>
                            <select id="adm_req_add_credit" class="form-select form-select-sm">
                                <option value="">&ndash;</option>
                                {foreach $optionalCreditTypes as $opt}
                                    <option value="{$opt.typeId}">{if $opt.isPart}&nbsp;&nbsp;&nbsp;&nbsp;&#8627;&nbsp;{/if}{$opt.name nofilter}</option>
                                {/foreach}
                            </select>
                        </div>
                    </div>
                {/if}

                <p class="text-muted small mb-0 mt-2">{$l10n->get('PLG_REQUIREMENTS_CREDITED_PERIOD_HELP')}</p>
            </div>
        </div>
    {/if}

    {if $showFiles}
        <style>
            #adm_req_files_card.adm-req-files-over { outline: 2px dashed var(--bs-primary); outline-offset: -2px; background: var(--bs-primary-bg-subtle); }
        </style>
        <div class="card admidio-field-group" id="adm_req_files_card">
            <div class="card-header">{$l10n->get('PLG_REQUIREMENTS_FILES')}</div>
            <div class="card-body">
                {if $files|@count eq 0}
                    <p class="text-muted mb-3">{$filesNone}</p>
                {else}
                    <ul class="list-group list-group-flush mb-3">
                        {foreach $files as $file}
                            <li class="list-group-item d-flex justify-content-between align-items-center px-0" id="{$file.id}">
                                <span>
                                    <i class="bi bi-paperclip"></i>
                                    <a href="{$file.url}">{$file.name nofilter}</a>
                                    <span class="text-muted small">({$file.size})</span>
                                </span>
                                {if $file.deleteAction}
                                    <span>{include 'sys-template-parts/list.functions.tpl' listId='requirements-files' listRow=$file data=['actions' => [$file.deleteAction]]}</span>
                                {/if}
                            </li>
                        {/foreach}
                    </ul>
                {/if}

                {if $filesUploadable}
                    {include 'sys-template-parts/form.file.tpl' data=$elements['adm_requirements_files']}
                    {include 'sys-template-parts/form.description.tpl' data=$elements['adm_requirements_files_help']}
                {/if}
            </div>
        </div>
    {/if}

    <div class="card admidio-field-group">
        <div class="card-header">{$l10n->get('SYS_COMMENT')}</div>
        <div class="card-body">
            {include 'sys-template-parts/form.multiline.tpl' data=$elements['rqa_comments']}
            {if $showActivityStatus}
                {include 'sys-template-parts/form.select.tpl' data=$elements['rqa_status']}
            {/if}
        </div>
    </div>

    <div class="form-alert" style="display: none;">&nbsp;</div>
    {if not $readOnly}
        {include 'sys-template-parts/form.button.tpl' data=$elements['adm_button_save']}
    {/if}
    {include file="sys-template-parts/system.info-create-edit.tpl"}
</form>
