<?php
// Pilot intel, full page. The same tool is the Intel panel in the main view.
require_once('../config.php');
require_once('../tools-page.inc.php');
tp_page_require_login();
tp_page_open('Pilot intel', 'intel');
tp_intel_markup(false);
tp_page_close(array('js/tools/tools-common.js', 'js/tools/intel.js'));
