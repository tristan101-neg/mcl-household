<?php
// includes/fb_config.php — Facebook Page connection for "Import from Facebook"
// (Website → Community posts). Keep this file private: never share or commit the token.
//
// HOW TO GET THESE TWO VALUES (one time, about 10 minutes)
// Must be done by someone with a role on the Cong. Nonoy Libanan Facebook Page
// (admin, or allowed to manage its content).
//
//  1. Go to https://developers.facebook.com → log in → "My Apps" → "Create App".
//     Pick the option for managing a Facebook Page. Any app name is fine (e.g. "MCL Cares Website").
//     The app can stay in Development mode — it only needs to work for you.
//
//  2. Open the Graph API Explorer: https://developers.facebook.com/tools/explorer
//     • Meta App: choose the app you just made
//     • Add these permissions: pages_show_list, pages_read_engagement
//     • Click "Generate Access Token" and allow access to the Cong. Nonoy Libanan Page.
//
//  3. Make the token long-lived: open https://developers.facebook.com/tools/debug/accesstoken
//     paste the token → "Debug" → at the bottom click "Extend Access Token" → copy the new token.
//
//  4. Back in the Graph API Explorer, paste that long-lived token in the Access Token box,
//     type   me/accounts   in the query box and click Submit.
//     Find the Cong. Nonoy Libanan Page in the result and copy its:
//        "id"           → page_id below
//        "access_token" → page_token below   (a Page token made this way does not expire)
//
//  5. Save this file and upload it to includes/ . Then open Website → Community posts →
//     "Import from Facebook".
//
// If someone removes your access to the Page or changes your Facebook password, the token
// stops working — just repeat steps 2–4.

return [
    'page_id'       => 'PASTE_PAGE_ID_HERE',
    'page_token'    => 'PASTE_PAGE_ACCESS_TOKEN_HERE',
    'graph_version' => 'v24.0',
];