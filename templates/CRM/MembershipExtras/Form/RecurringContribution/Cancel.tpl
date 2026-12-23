<div class="crm-block crm-form-block crm-payment-plan-cancel-form-block membershipextras-cancel" data-settings="{$settings|escape}">
  {foreach from=$messages item=message}
    <div class="{if $message.type eq 'warning'}messages warning no-popup{else}help{/if}">
      <i class="crm-i {if $message.type eq 'warning'}fa-exclamation-triangle{else}fa-info-circle{/if}" aria-hidden="true"></i>
      {if $message.lead}<strong>{$message.lead|escape}</strong>{/if}
      {$message.text|escape}
    </div>
  {/foreach}
  {if $memberships}
    <div class="crm-section membershipextras-cancel-memberships">
      <h3>{ts}Linked memberships{/ts}</h3>
      <table class="selector row-highlight">
        <thead>
          <tr>
            <th>{ts}Membership type{/ts}</th>
            <th>{ts}Start date{/ts}</th>
            <th>{ts}End date{/ts}</th>
            <th>{ts}Status{/ts}</th>
          </tr>
        </thead>
        <tbody>
          {foreach from=$memberships item=membership}
            <tr data-membership-id="{$membership.id}">
              <td>{$membership.label|escape}</td>
              <td>{$membership.start_date_display}</td>
              <td class="membershipextras-cancel-end-date">{$membership.end_date_display}</td>
              <td>{$membership.status|escape}</td>
            </tr>
          {/foreach}
        </tbody>
      </table>
      {foreach from=$endedMembershipNotices item=notice}
        <div class="help"><i class="crm-i fa-info-circle" aria-hidden="true"></i> {$notice|escape}</div>
      {/foreach}
    </div>
  {/if}
  {if array_key_exists('cancel_reason', $form)}
    <fieldset class="crm-section membershipextras-cancel-question membershipextras-cancel-reason">
      <legend>{$form.cancel_reason.label}</legend>
      {foreach from=$reasonHelp key=value item=help}
        <div class="membershipextras-cancel-answer">
          {$form.cancel_reason.$value.html}
          <div class="description" id="cancel_reason_{$value}_help">{$help|escape}</div>
        </div>
      {/foreach}
    </fieldset>
  {/if}
  {if array_key_exists('end_date_option', $form)}
    <fieldset class="crm-section membershipextras-cancel-question membershipextras-cancel-end-date-question">
      <legend>{$form.end_date_option.label}</legend>
      {foreach from=$endDateHelp key=value item=help}
        <div class="membershipextras-cancel-answer">
          {$form.end_date_option.$value.html}
          {if $value eq 'date'}{$form.end_date.html}{/if}
          <div class="description" id="end_date_option_{$value}_help" data-help="{$value}"{if $value eq 'date'} aria-live="polite"{/if}>{$help|escape}</div>
        </div>
      {/foreach}
    </fieldset>
  {/if}
  {if array_key_exists('pending_instalments', $form)}
    <fieldset class="crm-section membershipextras-cancel-question membershipextras-cancel-instalments">
      <legend>{$form.pending_instalments.label}</legend>
      <p class="description">{$instalmentsQuestion.count_line|escape}</p>
      {foreach from=$instalmentsQuestion.help key=value item=help}
        <div class="membershipextras-cancel-answer">
          {$form.pending_instalments.$value.html}
          <div class="description" id="pending_instalments_{$value}_help">{$help|escape}</div>
        </div>
      {/foreach}
      {if $instalmentsQuestion.leave_note}
        <div class="help membershipextras-cancel-leave-note">
          <i class="crm-i fa-info-circle" aria-hidden="true"></i>
          {$instalmentsQuestion.leave_note|escape}
        </div>
      {/if}
    </fieldset>
  {/if}
  {if $notChangedNotice}
    <div class="help membershipextras-cancel-not-changed">
      <i class="crm-i fa-info-circle" aria-hidden="true"></i>
      {$notChangedNotice|escape}
    </div>
  {/if}
  <div class="crm-section membershipextras-cancel-confirm">
    <h3>{ts}On confirm{/ts}</h3>
    <ul aria-live="polite">
      {foreach from=$confirmLines key=index item=line}
        <li data-line="{$index}"{if !$line.is_default} style="display: none;"{/if}>{$line.text|escape}</li>
      {/foreach}
    </ul>
  </div>
  <div class="crm-submit-buttons">
    {include file="CRM/common/formButtons.tpl" location="bottom"}
  </div>
</div>
