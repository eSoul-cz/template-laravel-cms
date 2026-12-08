{!! langText('forms.mail.intro', format: ['form' => $submission->form]) !!}

{!! langText('forms.mail.name', format: ['name' => $submission->name]) !!}
{!! langText('forms.mail.email', format: ['email' => $submission->email]) !!}

{!! $submission->message !!}

{!! langText('forms.mail.replyHint') !!}
