<?php

namespace App\DataDefinitions\Models\Partner;

use App\DataDefinitions\DataDefinition;
use App\Models\Club;
use App\Models\Voucher;
use App\Services\EntitlementService;
use Illuminate\Database\Eloquent\Model;

class ClubDataDefinition extends DataDefinition
{
    /**
     * Unique for data definitions, url-friendly name for CRUD purposes.
     *
     * @var string
     */
    public $name = 'clubs';

    /**
     * The model associated with the definition.
     *
     * @var Model
     */
    public $model;

    /**
     * Settings.
     *
     * @var array
     */
    public $settings;

    /**
     * Model fields for list, edit, view.
     *
     * @var array
     */
    public $fields;

    /**
     * Constructor.
     */
    public function __construct()
    {
        // Set the model
        $this->model = new Club;

        // Birthday reward settings are voucher-based, so they only exist for
        // partners with the vouchers feature. Selecting a voucher enables the
        // reward; the empty option disables it. Options are scoped to the club
        // being edited (vouchers of other clubs/partners are rejected on save
        // via the in::option_keys rule).
        $birthdayFields = [];
        $partner = auth('partner')->user();

        if ($partner && app(EntitlementService::class)->can($partner, 'vouchers')) {
            $clubId = request()->route('id');

            $voucherOptions = ['' => trans('common.birthday_reward_disabled_option')];

            if ($clubId) {
                $voucherOptions += Voucher::query()
                    ->where('club_id', $clubId)
                    ->whereHas('club', fn ($query) => $query->where('created_by', $partner->id))
                    ->where('is_active', true)
                    ->orderBy('name')
                    ->pluck('name', 'id')
                    ->all();
            }

            $birthdayFields = [
                'meta.birthday_voucher_id' => [
                    'text' => trans('common.birthday_voucher'),
                    'help' => trans('common.birthday_voucher_help'),
                    'type' => 'select',
                    'options' => $voucherOptions,
                    'validate' => ['nullable', 'in::option_keys'],
                    'actions' => ['edit', 'view'],
                ],
                'meta.birthday_voucher_validity_days' => [
                    'text' => trans('common.birthday_validity_days'),
                    'help' => trans('common.birthday_validity_days_help'),
                    'type' => 'string',
                    'format' => 'number',
                    'min' => 1,
                    'step' => 1,
                    'default' => 14,
                    'default_when_null' => 14,
                    'validate' => ['nullable', 'integer', 'between:1,90'],
                    'actions' => ['edit', 'view'],
                ],
            ];
        }

        // Define the fields for the data definition
        $this->fields = [
            'name' => [
                'text' => trans('common.name'),
                'help' => trans('common.club_name_text'),
                'type' => 'string',
                'highlight' => true,
                'searchable' => true,
                'sortable' => true,
                'validate' => ['required', 'max:120'],
                'actions' => ['list', 'insert', 'edit', 'view', 'export'],
                'ai' => [
                    'enabled' => true,
                    'autoFill' => true,
                    'autoFillPrompt' => "Suggest a name (used for internal use, not public) for a club. Clubs help organize cards and delineate staff roles. Use names with separate words like 'Summer Campaign', 'Bar in Location', and 'Restaurant Location A'. Provide only the name, without any introductory phrases, quotation marks, or additional comments.",
                ],
            ],
            'is_active' => [
                'text' => trans('common.active'),
                'type' => 'boolean',
                'validate' => ['nullable', 'boolean'],
                'format' => 'icon',
                'sortable' => true,
                'default' => true,
                'help' => trans('common.club_is_active_text'),
                'classes::list' => 'lg-only:hidden',
                'actions' => ['list', 'insert', 'edit', 'view', 'export'],
            ],
            ...$birthdayFields,
            'created_at' => [
                'text' => trans('common.created'),
                'type' => 'date_time',
                'actions' => ['view', 'export'],
            ],
            'created_by' => [
                'text' => trans('common.created_by'),
                'type' => 'user.partner',
                'actions' => ['view', 'export'],
            ],
            'updated_at' => [
                'text' => trans('common.updated'),
                'type' => 'date_time',
                'actions' => ['view', 'export'],
            ],
            'updated_by' => [
                'text' => trans('common.updated_by'),
                'type' => 'user.partner',
                'actions' => ['view', 'export'],
            ],
        ];

        // Define the general settings for the data definition
        $this->settings = [
            // Icon
            'icon' => 'layers',
            // Title (plural of subject)
            'title' => trans('common.clubs'),
            // Override title (this title is shown in every view, without sub title like "Edit item" or "View item")
            'overrideTitle' => null,
            // Description
            'description' => null,
            // Guard of user that manages this data (member, staff, partner or admin)
            // This guard is also used for routes and to include the correct Blade layout
            'guard' => 'partner',
            // If set, these role(s) are required
            'roles' => [1],
            // Used for updating forms like profile, where user has to enter current password in order to save
            'editRequiresPassword' => false,
            // If true, the visitor is redirected to the edit form
            'redirectListToEdit' => false,
            // This column has to match auth($guard)->user()->id if 'redirectListToEdit' == true (usually it will be 'id' or 'created_by')
            'redirectListToEditColumn' => null,
            // If true, the user id must match the created_by field
            'userMustOwnRecords' => true,
            // Should there be checkboxes for all rows
            'multiSelect' => true,
            // Default items per page for pagination
            'itemsPerPage' => 10,
            // Order by column
            'orderByColumn' => 'id',
            // Order direction, 'asc' or 'desc'
            'orderDirection' => 'desc',
            // Possible actions for the data
            'actions' => [
                'subject_column' => 'name', // This column is used for page titles and delete confirmations
                'list' => true,
                'insert' => true,
                'edit' => true,
                'delete' => true,
                'view' => true,
                'export' => true,
            ],
        ];
    }

    /**
     * Do not modify below this line.
     *
     * ---------------------------------
     */

    /**
     * Retrieve data based on fields.
     */
    public function getData(?string $dateDefinitionName = null, string $dateDefinitionView = 'list', array $options = [], ?Model $model = null, array $settings = [], array $fields = []): array
    {
        return parent::getData($this->name, $dateDefinitionView, $options, $this->model, $this->settings, $this->fields);
    }

    /**
     * Parse settings.
     */
    public function getSettings(array $settings): array
    {
        return parent::getSettings($this->settings);
    }
}
