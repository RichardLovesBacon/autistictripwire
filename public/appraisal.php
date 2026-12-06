<?php
// Price check, full page. The same tool is the Price check panel in the main view.
require_once('../config.php');
require_once('../tools-page.inc.php');
require_once('../appraisal.inc.php');
tp_page_require_login();
tp_page_open('Price check', 'appraisal');
tp_appraisal_markup(false);
tp_page_close(array('js/tools/tools-common.js', 'js/tools/appraisal.js'));
