SET FOREIGN_KEY_CHECKS=0;
DROP TABLE IF EXISTS `membershipextras_subscription_line`;
DROP TABLE IF EXISTS `membershipextras_payment_scheme`;
DROP TABLE IF EXISTS `membershipextras_term_flag`;
SET FOREIGN_KEY_CHECKS=1;

-- /*******************************************************
-- *******************************************************/
CREATE TABLE `membershipextras_subscription_line` (
  `id` int unsigned NOT NULL AUTO_INCREMENT  COMMENT 'Discount Item ID',
  `contribution_recur_id` int unsigned NOT NULL   COMMENT 'ID of the recurring contribution.',
  `line_item_id` int unsigned NOT NULL   COMMENT 'ID of the line item related to the recurring contribution.',
  `start_date` datetime NULL   COMMENT 'Start date of the period for the membership/recurring contribution.',
  `end_date` datetime NULL   COMMENT 'End date of the period for the membership/recurring contribution.',
  `auto_renew` tinyint NOT NULL  DEFAULT false COMMENT 'If the line-item should be auto-renewed or not.',
  `is_removed` tinyint NOT NULL  DEFAULT false COMMENT 'If the line-item has been marked as removed or not.',

  PRIMARY KEY (`id`),

  UNIQUE INDEX `index_contribrecurid_lineitemid` (
    contribution_recur_id,
    line_item_id
  ),

  CONSTRAINT FK_membershipextras_subscription_line_contribution_recur_id
    FOREIGN KEY (`contribution_recur_id`) REFERENCES `civicrm_contribution_recur`(`id`)
    ON DELETE CASCADE,

  CONSTRAINT FK_membershipextras_subscription_line_line_item_id
    FOREIGN KEY (`line_item_id`) REFERENCES `civicrm_line_item`(`id`)
    ON DELETE CASCADE
);

-- /*******************************************************
-- *
-- * membershipextras_payment_scheme
-- *
-- * A table that store payment scheme that will be used for creating a payment plan
-- *
-- *******************************************************/
CREATE TABLE `membershipextras_payment_scheme` (
  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT 'Unique PaymentScheme ID',
  `name` varchar(250) NOT NULL,
  `admin_title` varchar(250),
  `description` varchar(500),
  `public_title` varchar(250) NOT NULL,
  `public_description` varchar(500) NOT NULL,
  `payment_processor` int unsigned NOT NULL,
  `permission` varchar(10) NOT NULL,
  `enabled` tinyint NOT NULL DEFAULT false,
  `parameters` text NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT FK_membershipextras_payment_scheme_payment_processor FOREIGN KEY (`payment_processor`) REFERENCES `civicrm_payment_processor`(`id`) ON DELETE CASCADE
)
ENGINE=InnoDB;

-- /*******************************************************
-- *
-- * membershipextras_term_flag
-- *
-- * An unused row means that the next payment completed on this contribution or
-- * payment plan adds one term to the membership. A used row is kept, so the
-- * same renewal never adds a second term.
-- *
-- *******************************************************/
CREATE TABLE `membershipextras_term_flag` (
  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT 'Unique MembershipTermFlag ID',
  `entity_table` varchar(64) NOT NULL COMMENT 'civicrm_contribution or civicrm_contribution_recur',
  `entity_id` int unsigned NOT NULL COMMENT 'The contribution or payment plan that pays for the term',
  `membership_id` int unsigned NOT NULL COMMENT 'The membership that gets the term',
  `applied_date` datetime COMMENT 'When the term was added. Empty until then',
  `applied_contribution_id` int unsigned COMMENT 'The contribution whose payment added the term',
  `is_rejoin` tinyint NOT NULL DEFAULT 0 COMMENT 'Was the membership cancelled when the renewal was set up?',
  `created_date` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'When the renewal was set up',
  `source` varchar(64) COMMENT 'The step that created the flag: renew_form, webform, contribution_page or release_fill',
  PRIMARY KEY (`id`),
  UNIQUE INDEX `UI_entity_membership` (entity_table, entity_id, membership_id),
  CONSTRAINT FK_membershipextras_term_flag_membership_id FOREIGN KEY (`membership_id`) REFERENCES `civicrm_membership`(`id`) ON DELETE CASCADE,
  CONSTRAINT FK_membershipextras_term_flag_applied_contribution_id FOREIGN KEY (`applied_contribution_id`) REFERENCES `civicrm_contribution`(`id`) ON DELETE SET NULL
)
ENGINE=InnoDB;
