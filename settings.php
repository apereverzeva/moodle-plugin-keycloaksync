<?php
// This file is part of Moodle - http://moodle.org/

defined('MOODLE_INTERNAL') || die();

if ($hassiteconfig) {
    $settings = new admin_settingpage('local_keycloaksync', get_string('pluginname', 'local_keycloaksync'));
    $ADMIN->add('localplugins', $settings);

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/auth',
        get_string('settings:auth', 'local_keycloaksync'),
        get_string('settings:auth_desc', 'local_keycloaksync'),
        'oauth2',
        PARAM_PLUGIN
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/keycloakbaseurl',
        get_string('settings:keycloakbaseurl', 'local_keycloaksync'),
        get_string('settings:keycloakbaseurl_desc', 'local_keycloaksync'),
        '',
        PARAM_URL
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/realm',
        get_string('settings:realm', 'local_keycloaksync'),
        get_string('settings:realm_desc', 'local_keycloaksync'),
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/clientid',
        get_string('settings:clientid', 'local_keycloaksync'),
        get_string('settings:clientid_desc', 'local_keycloaksync'),
        '',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configpasswordunmask(
        'local_keycloaksync/clientsecret',
        get_string('settings:clientsecret', 'local_keycloaksync'),
        get_string('settings:clientsecret_desc', 'local_keycloaksync'),
        ''
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/pagesize',
        get_string('settings:pagesize', 'local_keycloaksync'),
        get_string('settings:pagesize_desc', 'local_keycloaksync'),
        100,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/requesttimeout',
        get_string('settings:requesttimeout', 'local_keycloaksync'),
        get_string('settings:requesttimeout_desc', 'local_keycloaksync'),
        300,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_keycloaksync/servercreatedfilter',
        get_string('settings:servercreatedfilter', 'local_keycloaksync'),
        get_string('settings:servercreatedfilter_desc', 'local_keycloaksync'),
        0
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/employeegroup',
        get_string('settings:employeegroup', 'local_keycloaksync'),
        get_string('settings:employeegroup_desc', 'local_keycloaksync'),
        'Employee',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_keycloaksync/enabledonly',
        get_string('settings:enabledonly', 'local_keycloaksync'),
        get_string('settings:enabledonly_desc', 'local_keycloaksync'),
        1
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/clientplusgroup',
        get_string('settings:clientplusgroup', 'local_keycloaksync'),
        get_string('settings:clientplusgroup_desc', 'local_keycloaksync'),
        'Partner',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/employeecohort',
        get_string('settings:employeecohort', 'local_keycloaksync'),
        get_string('settings:employeecohort_desc', 'local_keycloaksync'),
        'Employee',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/clientcohort',
        get_string('settings:clientcohort', 'local_keycloaksync'),
        get_string('settings:clientcohort_desc', 'local_keycloaksync'),
        'Client',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/clientpluscohort',
        get_string('settings:clientpluscohort', 'local_keycloaksync'),
        get_string('settings:clientpluscohort_desc', 'local_keycloaksync'),
        'Partner',
        PARAM_TEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/createdatprofilefield',
        get_string('settings:createdatprofilefield', 'local_keycloaksync'),
        get_string('settings:createdatprofilefield_desc', 'local_keycloaksync'),
        'keycloak_created_at',
        PARAM_ALPHANUMEXT
    ));

    $settings->add(new admin_setting_configtext(
        'local_keycloaksync/fullreconcilehours',
        get_string('settings:fullreconcilehours', 'local_keycloaksync'),
        get_string('settings:fullreconcilehours_desc', 'local_keycloaksync'),
        24,
        PARAM_INT
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_keycloaksync/removeabsentusers',
        get_string('settings:removeabsentusers', 'local_keycloaksync'),
        get_string('settings:removeabsentusers_desc', 'local_keycloaksync'),
        0
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_keycloaksync/skipmissingemail',
        get_string('settings:skipmissingemail', 'local_keycloaksync'),
        get_string('settings:skipmissingemail_desc', 'local_keycloaksync'),
        1
    ));

    $settings->add(new admin_setting_configcheckbox(
        'local_keycloaksync/lowerusernames',
        get_string('settings:lowerusernames', 'local_keycloaksync'),
        get_string('settings:lowerusernames_desc', 'local_keycloaksync'),
        1
    ));
}
