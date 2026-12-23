/**
 * Keeps the cancel form in step with the answers.
 *
 * The form makes every text on the server. This script only shows and hides
 * them, and fills in the dates chosen.
 */
(function ($) {
  'use strict';

  var ENDED = 'is_ended';

  /**
   * Sets up one cancel form. It can be opened in a page or in a popup.
   */
  function init($block) {
    if ($block.data('membershipextrasCancelReady')) {
      return;
    }
    $block.data('membershipextrasCancelReady', true);

    var settings = $block.data('settings');
    var $form = $block.closest('form');
    var $reason = $form.find('input[name="cancel_reason"]');
    var $endDateOption = $form.find('input[name="end_date_option"]');
    var $endDate = $form.find('input[name="end_date"]');
    var $instalments = $form.find('input[name="pending_instalments"]');

    /**
     * Reads what staff have answered so far.
     */
    function getAnswers() {
      return {
        reason: $reason.length ? $reason.filter(':checked').val() : null,
        endDateOption: $endDateOption.filter(':checked').val(),
        endDate: $endDate.val() || '',
        instalments: $instalments.length ? $instalments.filter(':checked').val() : null
      };
    }

    /**
     * Gets the date that the memberships end on, as Y-m-d, or null to keep them.
     */
    function getNewEndDate(answers) {
      if (!settings.endDate || answers.reason !== 'member_leaving') {
        return null;
      }
      if (answers.endDateOption === 'today') {
        return settings.endDate.today;
      }
      if (answers.endDateOption === 'date') {
        return answers.endDate || null;
      }

      return null;
    }

    /**
     * Works out which memberships a new end date changes, as the server does.
     */
    function getEndDateChanges(newEndDate) {
      var live = $.grep(settings.memberships, function (membership) {
        return !membership[ENDED];
      });

      return {
        tooEarly: $.grep(live, function (membership) {
          return newEndDate && membership.start_date && newEndDate < membership.start_date;
        }),
        changing: $.grep(live, function (membership) {
          return newEndDate && (!membership.end_date || newEndDate < membership.end_date);
        })
      };
    }

    /**
     * Formats a Y-m-d date as CRM_Utils_Date::customFormat() does with the
     * full date format, so that it matches the dates around it.
     */
    function formatDate(date) {
      var parts = date.split('-');
      var month = parseInt(parts[1], 10);
      var day = parseInt(parts[2], 10);
      var weekday = new Date(parseInt(parts[0], 10), month - 1, day).getDay();
      var suffixes = {1: 'st', 2: 'nd', 3: 'rd', 21: 'st', 22: 'nd', 23: 'rd', 31: 'st'};
      var values = {
        a: settings.dates.shortDays[weekday],
        A: settings.dates.days[weekday],
        b: settings.dates.shortMonths[month],
        B: settings.dates.months[month],
        d: parts[2],
        e: (day < 10 ? ' ' : '') + day,
        E: String(day),
        f: suffixes[day] || 'th',
        m: parts[1],
        Y: parts[0],
        y: parts[0].substr(2)
      };

      return settings.dates.format.replace(/%D/g, '%m/%d/%y').replace(/%([aAbBdeEfmYy])/g, function (token, letter) {
        return values[letter];
      });
    }

    function updateEndDateQuestion(answers, newEndDate, changes) {
      var $question = $form.find('.membershipextras-cancel-end-date-question');
      var $hint = $question.find('[data-help="date"]');
      var hint = settings.endDate.help.date;

      $question.toggle(answers.reason === 'member_leaving');
      if (answers.endDateOption === 'date') {
        if (!newEndDate) {
          hint = settings.endDate.hints.empty;
        }
        else if (changes.tooEarly.length) {
          hint = changes.tooEarly[0].too_early_hint;
        }
        else if (!changes.changing.length) {
          hint = settings.endDate.hints.unchanged;
        }
        else if (newEndDate > settings.endDate.today) {
          hint = settings.endDate.hints.future;
        }
      }
      // Only when it changes, or screen readers would read it out every time.
      if ($hint.text() !== hint) {
        $hint.text(hint);
      }
    }

    /**
     * Shows the new end date in the table, next to the one it replaces.
     */
    function updateMembershipsTable(answers, newEndDate, changes) {
      var changingIDs = $.map(changes.changing, function (membership) {
        return membership.id;
      });

      $.each(settings.memberships, function (i, membership) {
        var $cell = $form.find('tr[data-membership-id="' + membership.id + '"] .membershipextras-cancel-end-date');
        var isChanging = !changes.tooEarly.length && $.inArray(membership.id, changingIDs) !== -1;

        $cell.empty();
        if (!isChanging) {
          $cell.text(membership.end_date_display);
          return;
        }
        if (membership.end_date_display) {
          $cell.append($('<s>').text(membership.end_date_display), ' \u2192 ');
        }
        $cell.append($('<strong>').text(formatDate(newEndDate)));
      });
    }

    /**
     * Describes the answers the way the "On confirm" lines say when they apply.
     */
    function getState(answers, newEndDate, changes) {
      var end = 'keep';
      if (answers.reason === 'member_leaving' && answers.endDateOption !== 'keep') {
        if (!newEndDate) {
          end = 'empty';
        }
        else if (changes.tooEarly.length) {
          end = 'too_early';
        }
        else if (!changes.changing.length) {
          end = 'none';
        }
        else {
          end = 'changed';
        }
      }

      return {
        reason: answers.reason,
        end: end,
        changed: end === 'changed' ? changes.changing.length : 0,
        instalments: answers.instalments
      };
    }

    function appliesTo(when, state) {
      var applies = true;
      $.each(when, function (key, value) {
        if (String(state[key]) !== String(value)) {
          applies = false;
        }
      });

      return applies;
    }

    function updateConfirmLines(answers, newEndDate, state) {
      $.each(settings.confirmLines, function (index, line) {
        var $line = $form.find('.membershipextras-cancel-confirm li[data-line="' + index + '"]');
        var text = line.text;
        if (newEndDate && text.indexOf(settings.dateMarker) !== -1) {
          text = text.split(settings.dateMarker).join(formatDate(newEndDate));
        }
        // Only when it changes, or screen readers would read the whole list.
        if ($line.text() !== text) {
          $line.text(text);
        }
        $line.toggle(appliesTo(line.when, state));
      });
    }

    function update() {
      var answers = getAnswers();
      var newEndDate = getNewEndDate(answers);
      var changes = getEndDateChanges(newEndDate);

      if (settings.endDate) {
        updateEndDateQuestion(answers, newEndDate, changes);
      }
      updateMembershipsTable(answers, newEndDate, changes);
      $form.find('.membershipextras-cancel-leave-note').toggle(answers.instalments === 'leave');
      updateConfirmLines(answers, newEndDate, getState(answers, newEndDate, changes));
    }

    $form.on('change', 'input[name="cancel_reason"], input[name="end_date_option"], input[name="end_date"], input[name="pending_instalments"]', update);

    function selectAnotherDate() {
      var $other = $endDateOption.filter('[value="date"]');
      if (!$other.prop('checked')) {
        $other.prop('checked', true).trigger('change');
      }
    }

    // Clicking or typing in the date field, or a date set there any other
    // way, selects "On another date". Moving to the field with the keyboard
    // doesn't. The visible date input is added by CiviCRM after this runs.
    $form.on('mousedown input', '.membershipextras-cancel-end-date-question input.crm-form-date', selectAnotherDate);
    $endDate.on('change', function () {
      if ($endDate.val()) {
        selectAnotherDate();
      }
    });

    update();
  }

  function initAll() {
    $('.membershipextras-cancel').each(function () {
      init($(this));
    });
  }

  $(initAll);
  $(document).on('crmLoad', initAll);
})(CRM.$);
