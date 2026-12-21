CREATE TABLE /*_*/movecategory_item (
  mci_id INT UNSIGNED AUTO_INCREMENT NOT NULL,
  mci_batch_id INT UNSIGNED NOT NULL,
  mci_page_id INT UNSIGNED NOT NULL,
  mci_namespace INT NOT NULL,
  mci_title VARBINARY(255) NOT NULL,
  mci_status VARBINARY(16) NOT NULL,
  mci_attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  mci_error BLOB NULL,
  mci_updated BINARY(14) NOT NULL,
  PRIMARY KEY(mci_id),
  INDEX mci_batch_status (mci_batch_id, mci_status),
  INDEX mci_page (mci_page_id)
) /*$wgDBTableOptions*/;
