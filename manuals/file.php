<?php
// Anonymous delivery is page-only, even after catalog activation.
header('Cache-Control: no-store');
http_response_code(404);
exit('Manual not found.');
