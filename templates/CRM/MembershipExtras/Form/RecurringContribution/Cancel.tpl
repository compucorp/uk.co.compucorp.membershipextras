<div class="crm-block crm-form-block crm-payment-plan-cancel-form-block">
  {foreach from=$messages item=message}
    <div class="{if $message.type eq 'warning'}messages status no-popup{else}help{/if}">
      <i class="crm-i {if $message.type eq 'warning'}fa-exclamation-triangle{else}fa-info-circle{/if}" aria-hidden="true"></i>
      {if $message.lead}<strong>{$message.lead|escape}</strong>{/if}
      {$message.text|escape}
    </div>
  {/foreach}
  <input type="hidden" name="force_cancellation" value="1">
  {if $isMembershipextrasPaymentPlan}
  <table class="form-layout-compressed">
    <tbody>
      <tr>
        <td class="label">
          <label>{$form.cancel_pending_installments.label}</label>
        </td>
        <td>
          {$form.cancel_pending_installments.html}
        </td>
      </tr>
      <tr>
        <td class="label">
          <label>{$form.cancel_memberships.label}</label>
        </td>
        <td>
          {$form.cancel_memberships.html}
        </td>
      </tr>
    </tbody>
  </table>
  {/if}
  <div class="crm-submit-buttons">
    {include file="CRM/common/formButtons.tpl" location="bottom"}
  </div>
</div>
