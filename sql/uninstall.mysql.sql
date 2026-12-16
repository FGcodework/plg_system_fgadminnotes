DROP TABLE IF EXISTS `#__fgadminnotes`;
DROP TABLE IF EXISTS `#__fgadminnotes_revisions`;
DELETE FROM `#__user_profiles` WHERE `profile_key` = 'fgadminnotes.sharedSeen';
