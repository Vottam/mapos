<?php

if (! defined('BASEPATH')) {
    exit('No direct script access allowed');
}

class Email extends CI_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->library('email');
    }

    public function process()
    {
        if (! $this->input->is_cli_request()) {
            show_404();
        }

        // Historical worker route. The queue is audit-only and this route is
        // permanently inert: it never claims, retries or dispatches records.
        $this->email->send_queue();
        log_message('error', 'MapOS legacy email worker route invoked; no queue command executed.');
    }

    public function retry()
    {
        if (! $this->input->is_cli_request()) {
            show_404();
        }

        $this->email->retry_queue();
        log_message('error', 'MapOS legacy email retry route invoked; no queue command executed.');
    }
}
