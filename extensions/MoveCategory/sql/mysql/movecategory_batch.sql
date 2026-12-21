CREATE TABLE /*_*/movecategory_batch (
  mcb_id INT UNSIGNED AUTO_INCREMENT NOT NULL,
  mcb_from_title VARBINARY(255) NOT NULL,
  mcb_to_title VARBINARY(255) NOT NULL,
  mcb_user_id INT UNSIGNED NOT NULL,
  mcb_reason VARBINARY(500) NOT NULL,
  mcb_status VARBINARY(32) NOT NULL,
  mcb_move_status VARBINARY(32) NOT NULL,
  mcb_move_error BLOB NULL,
  mcb_error BLOB NULL,
  mcb_options MEDIUMBLOB NOT NULL,
  mcb_created BINARY(14) NOT NULL,
  mcb_started BINARY(14) DEFAULT NULL,
  mcb_finished BINARY(14) DEFAULT NULL,
  PRIMARY KEY(mcb_id),
  INDEX mcb_created (mcb_created),
  INDEX mcb_status (mcb_status)
) /*$wgDBTableOptions*/;
