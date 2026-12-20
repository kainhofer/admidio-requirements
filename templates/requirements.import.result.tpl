{include 'requirements.import.problems.tpl'}
{include 'requirements.import.rows.tpl'}

<a href="{$activitiesUrl}" class="btn btn-primary">
    <i class="bi bi-clipboard-check"></i> {$l10n->get('PLG_REQUIREMENTS_ACTIVITIES')}
</a>
<a href="{$restartUrl}" class="btn btn-secondary">
    <i class="bi bi-upload"></i> {$l10n->get('PLG_REQUIREMENTS_IMPORT')}
</a>
