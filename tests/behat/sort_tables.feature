@tool @tool_bass @javascript
Feature: Sort the tables of the bulk settings page and the presets page
  In order to find activities, configurations and presets in a long list
  As a teacher or an administrator
  I need to sort each table by its column headings

  Background:
    Given the following "users" exist:
      | username | firstname | lastname | email                |
      | teacher1 | Teacher   | 1        | teacher1@example.com |
    And the following "courses" exist:
      | fullname | shortname | format | summary |
      | Course 1 | C1        | topics |         |
    And the following "course enrolments" exist:
      | user     | course | role           |
      | teacher1 | C1     | editingteacher |
    And the following "activities" exist:
      | activity | name           | course | idnumber | grade |
      | assign   | Algebra essay  | C1     | a1       | 100   |
      | assign   | Geometry essay | C1     | a2       | 50    |
      | assign   | Aardvark essay | C1     | a3       | 20    |

  Scenario: Sort the activities, keeping the ticks, the filter and the preview
    Given I log in as "teacher1"
    And I am on the "C1:assign" "tool_bass > Bulk settings" page
    And "Algebra essay" "link" should appear before "Aardvark essay" "link" in the "tool_bass_table" "table"
    And I set the field "Select Algebra essay" to "1"
    When I click on "Name" "button" in the "tool_bass_table" "table"
    Then "Aardvark essay" "link" should appear before "Algebra essay" "link" in the "tool_bass_table" "table"
    And "Algebra essay" "link" should appear before "Geometry essay" "link" in the "tool_bass_table" "table"
    When I click on "Name" "button" in the "tool_bass_table" "table"
    Then "Geometry essay" "link" should appear before "Algebra essay" "link" in the "tool_bass_table" "table"
    And "Algebra essay" "link" should appear before "Aardvark essay" "link" in the "tool_bass_table" "table"
    And the field "Select Algebra essay" matches value "1"
    And the field "Select Geometry essay" matches value "0"
    # As numbers: 20, 50, 100.
    When I click on "Maximum grade" "button" in the "tool_bass_table" "table"
    Then "Aardvark essay" "link" should appear before "Geometry essay" "link" in the "tool_bass_table" "table"
    And "Geometry essay" "link" should appear before "Algebra essay" "link" in the "tool_bass_table" "table"
    When I set the field "Filter by name" to "zzz"
    And I click on "Name" "button" in the "tool_bass_table" "table"
    Then I should see "No activities match the filter."
    And "Algebra essay" "table_row" should not be visible
    # Sorting after a preview changes neither the settings nor the selection.
    When I set the field "Filter by name" to ""
    And I expand all fieldsets
    And I set the field "Change: Grade to pass" to "1"
    And I set the field "id_gradepass" to "10"
    And I press "Preview"
    And I click on "Name" "button" in the "tool_bass_table" "table"
    Then "Aardvark essay" "link" should appear before "Algebra essay" "link" in the "tool_bass_table" "table"
    And I press "Apply changes"
    And I should see "Activities changed: 1."
    And the "gradepass" of activity "a1" should be "10"

  Scenario: Sort the admin presets on a course's page and on the presets page
    Given I log in as "admin"
    And I am on the "C1:assign" "tool_bass > Bulk settings" page
    And I expand all fieldsets
    And I set the field "Change: Grade to pass" to "1"
    And I set the field "id_configname" to "Zebra setup"
    And I set the field "id_aspreset" to "1"
    And I click on "id_saveconfig" "button"
    And I should see "Zebra setup" in the "[data-region='tool_bass-savedconfigs']" "css_element"
    And I expand all fieldsets
    And I set the field "id_configname" to "Apple setup"
    And I set the field "id_aspreset" to "1"
    And I click on "id_saveconfig" "button"
    And "Apple setup" "table_row" should appear before "Zebra setup" "table_row"
    # The table starts in name order, so the first press turns it round.
    When I click on "Preset name" "button"
    Then "Zebra setup" "table_row" should appear before "Apple setup" "table_row"
    When I visit "/admin/tool/bass/presets.php"
    Then "Apple setup" "table_row" should appear before "Zebra setup" "table_row"
    When I click on "Preset name" "link"
    And I click on "Preset name" "link"
    Then "Zebra setup" "table_row" should appear before "Apple setup" "table_row"
