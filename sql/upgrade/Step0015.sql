-- /*******************************************************
-- *
-- * membershipextras_term_flag
-- *
-- * An unused row means that the next payment completed on this contribution or
-- * payment plan adds one term to the membership. A used row is kept, so the
-- * same renewal never adds a second term.
-- *
-- *******************************************************/
CREATE TABLE IF NOT EXISTS `membershipextras_term_flag` (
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
