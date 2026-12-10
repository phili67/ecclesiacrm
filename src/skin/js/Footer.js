var nss = ['translation'];

if ( window.CRM.all_plugins_i18keys !== false) {
    for (var ns in window.CRM.all_plugins_i18keys) {
        nss.push(ns);
    }
}

i18nextOpt = {
    lng: window.CRM.shortLocale,
    nsSeparator: false,
    keySeparator: false,
    pluralSeparator: false,
    contextSeparator: false,
    fallbackLng: false,
    ns: nss,
    defaultNS: 'translation',
    resources: {}
};

i18next.init(i18nextOpt);

i18next.addResourceBundle(window.CRM.shortLocale, 'translation', window.CRM.i18keys);

for (var ns in window.CRM.all_plugins_i18keys) {
    var new_ns_translation =  eval(window.CRM.all_plugins_i18keys[ns]);
    if (new_ns_translation === undefined) {
        continue;
    }
    i18next.addResourceBundle(window.CRM.shortLocale, ns, new_ns_translation);
}

$(function() {
    const calendarSidebarStateKey = 'calendarSidebarWasCollapsed';
    const isCalendarPage = /\/v2\/calendar\/?$/.test(window.location.pathname);
    const savedCalendarSidebarState = sessionStorage.getItem(calendarSidebarStateKey);

    if (isCalendarPage) {
        if (savedCalendarSidebarState === null) {
            sessionStorage.setItem(calendarSidebarStateKey, document.body.classList.contains('sidebar-collapse'));
        }

        if (!document.body.classList.contains('sidebar-collapse')) {
            $('[data-widget="pushmenu"]').PushMenu('toggle');
        }
    } else if (savedCalendarSidebarState !== null) {
        const wasSidebarCollapsed = savedCalendarSidebarState === 'true';

        if (document.body.classList.contains('sidebar-collapse') !== wasSidebarCollapsed) {
            $('[data-widget="pushmenu"]').PushMenu('toggle');
        }

        sessionStorage.removeItem(calendarSidebarStateKey);
    }

    // all bootbox are now localized
    bootbox.setDefaults({locale: window.CRM.lang});

    $(".multiSearch").select2({
        language: window.CRM.shortLocale,
        width: '100%',
        placeholder: i18next.t('Search'),
        minimumInputLength: 2,
        templateResult: function (result, container) {
            if (!result.globalSearch) {
                return result.text;
            }

            $(container).addClass('navbar-search-global-option');
            return $('<span class="navbar-search-global-content"></span>')
                .append($('<i class="fas fa-search-plus" aria-hidden="true"></i>'))
                .append($('<span></span>').text(result.text));
        },
        ajax: {
            url: window.CRM.root + "/api/search/quick/",
            dataType: 'json',
            delay: 300,
            data: function (params) {
                return {query: params.term};
            },
            headers: {
                "Authorization" : "Bearer "+window.CRM.jwtToken
            },
            processResults: function (data, params) {
                var term = params.term.trim();
                return {
                    results: [{
                        id: 'global-search',
                        text: $('.multiSearch').data('advanced-search-label') + ' : ' + term,
                        globalSearch: true,
                        uri: window.CRM.root + '/v2/people/list/none?search=' + encodeURIComponent(term)
                    }].concat(data)
                };
            },
            cache: true
        }
    });
    $(".multiSearch").each(function () {
        $(this).data('select2').$dropdown.find('.select2-dropdown').addClass('navbar-search-dropdown');
    });
    $(".multiSearch").on("select2:opening", function () {
        $(this).closest(".navbar-search-form").addClass("is-open");
    });
    $(".multiSearch").on("select2:close", function () {
        $(this).val(null).trigger('change.select2');
        $(this).closest(".navbar-search-form").removeClass("is-open");
    });
    $(".multiSearch").on("select2:select", function (e) {
        window.location.href = e.params.data.uri;
    });

    $(".date-picker").datepicker({format: window.CRM.datePickerformat, language: window.CRM.lang});

    $(".maxUploadSize").text(window.CRM.maxUploadSize);

    /* IMPORTANT : be careful
       You have to be careful with this part of code !!!!!
       this part of code will work in two different js code : PersonView.js and GroupList.js */
    $(document).on("click", ".emptyCart", function (e) {
        window.CRM.cart.emptyCart();
    });

    $(document).on("click", "#emptyCartToEvent", function (e) {
        window.CRM.cart.emptyCartToEvent();
    });

    $(document).on("click", "#emptyCartToGroup", function (e) {
        window.CRM.cart.emptyCartToGroup();
    });

    $(document).on("click", "#registerSoftware", function (e) {
        window.CRM.register()
    });

    // we manage now the dashboard and synchronize system
    window.CRM.DashboardRefreshTimer = setInterval(window.CRM.synchronize.refresh, window.CRM.iDashboardPageServiceIntervalTime * 1000);
    window.CRM.synchronize.refresh();

    // refresh the cart icon
    window.CRM.cart.refresh();

    // run all the jobs
    window.CRM.system.runTimerJobs();

    // when the window if focused
    window.onfocus = function () {
        window.CRM.synchronize.refresh();
    }

    $(document).on("click", "#deleteCart", function (e) {
        window.CRM.cart.delete(function (data) {
            var global_path = window.location.pathname;
            pathPersonView = global_path.includes("v2/people/person/view/");                                 

            if (data.status == "failure") {
                var box = window.CRM.DisplayAlert(i18next.t("Error text"), data.message);

                setTimeout(function () {
                    // be careful not to call box.hide() here, which will invoke jQuery's hide method
                    box.modal('hide');

                    if ((pathPersonView || global_path == "/v2/cart/view") && data != 'nothing was done') {
                        location.reload();
                    }
                }, 7000);
            } else if ((pathPersonView || global_path == "/v2/cart/view") && data != 'nothing was done') {
                location.reload();
            }
        });
    });

    $(document).on("click", "#deactivateCart", function (e) {
        window.CRM.cart.deactivate(function (data) {
            var global_path = window.location.pathname;
            pathPersonView = global_path.includes("v2/people/person/view/");
            path = global_path.substring(global_path.lastIndexOf("/") + 1);            
            path = path.split("?")[0].split("#")[0];            

            if (data.status == "failure") {
                var box = window.CRM.DisplayAlert(i18next.t("Error text"), data.message);

                setTimeout(function () {
                    // be careful not to call box.hide() here, which will invoke jQuery's hide method
                    box.modal('hide');

                    if ((pathPersonView || global_path == "/v2/cart/view") && data != 'nothing was done') {
                        location.reload();
                    }
                }, 7000);
            } else if ((pathPersonView || global_path == "/v2/cart/view") && data != 'nothing was done') {
                location.reload();
            }
        });
    });

    const colorScheme = window.matchMedia('(prefers-color-scheme: dark)');
    const applySystemTheme = function (persist = false) {
        const mode = colorScheme.matches ? 'dark' : 'light';
        const modeChanged = window.CRM.bDarkMode !== colorScheme.matches;
        window.CRM.darkMode(mode, persist || modeChanged);
    };

    if (colorScheme.addEventListener) {
        colorScheme.addEventListener('change', function () {
            applySystemTheme(true);
        });
    } else if (colorScheme.addListener) {
        colorScheme.addListener(function () {
            applySystemTheme(true);
        });
    }

    applySystemTheme();
    
    /*
      * Hacky fix for a bug in select2 with jQuery 3.6.0's new nested-focus "protection"
      * see: https://github.com/select2/select2/issues/5993
      * see: https://github.com/jquery/jquery/issues/4382
      *
      * TODO: Recheck with the select2 GH issue and remove once this is fixed on their side
      */

    $(document).on('select2:open', () => {
        let allFound = document.querySelectorAll('.select2-container--open .select2-search__field');
        allFound[allFound.length - 1].focus();
    });

    $('.exit-control-account').on('click', function () {
        var userId = $(this).data("userid");

        window.CRM.APIRequest({
            method: 'POST',
            path: 'users/exitControlAccount',
            data: JSON.stringify({"userID": userId})
        },function (data) {
            if (data.success) {
                window.location = window.CRM.root + "/v2/users/";
            }
        });
    });
});
