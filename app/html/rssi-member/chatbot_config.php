<?php
/**
 * Portal assistant settings. Change these, not the code.
 */
return [
    // Starting value only. Admins change who sees the assistant on the Assistant Settings page
    // (Work > Portal Assistant, or the gear icon in the chat). 'admin' = Admin only, 'all' = everyone.
    'rollout'        => 'admin',

    // Google Gemini (same key as rephrase.php: GEMINI_API_KEY in the environment / .env)
    'model'          => 'gemini-2.5-flash',
    'api_base'       => 'https://generativelanguage.googleapis.com/v1beta',
    'verify_ssl'     => false,          // same as rephrase.php; set true if the server has a CA bundle
    'timeout'        => 45,             // seconds per call to Gemini

    // Limits
    'max_question'   => 1000,           // characters per question
    'history_turns'  => 8,              // earlier messages sent along for context
    'max_tool_rounds'=> 5,              // lookups the assistant may chain for one answer
    'rate_limit'     => 20,             // questions per user ...
    'rate_window'    => 10,             // ... per this many minutes

    // Save questions and answers in chatbot_log (see migrations/chatbot_log.sql)
    'log'            => true,

    // Shown when something is outside the user's access
    'contact_text'   => 'Please contact the administration for this information.',
];
