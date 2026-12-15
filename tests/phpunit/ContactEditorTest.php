<?php

use Civi\Api4\Activity;
use Civi\Api4\ActivityContact;
use Civi\Api4\Contact;
use Civi\Api4\ContactType;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\OptionValue;
use Civi\Api4\Relationship;
use Civi\Api4\RelationshipType;
use Civi\Test\CiviEnvBuilder;
use Civi\Test\FormTrait;
use Civi\Test\HeadlessInterface;
use Civi\Test\HookInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;

/**
 * Tests for changing the contact type.
 *
 * Fixtures and assertions use APIv4. The contact type change itself goes
 * through APIv3 Contact.create, as that is the call the extension intercepts.
 *
 * @group headless
 */
class ContactEditorTest extends TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {

  use FormTrait;

  public function setUpHeadless(): CiviEnvBuilder {
    return \Civi\Test::headless()
      ->installMe(__DIR__)
      ->callback([__CLASS__, 'createCustomGroups'], 'contacteditor-custom-groups')
      ->apply();
  }

  public function setUp(): void {
    parent::setUp();
    unset(\Civi::$statics['CRM_Contacteditor_ChangeContactType']);
    CRM_Core_Config::singleton()->userPermissionClass->permissions = NULL;
  }

  /**
   * Test that a valid contact type change keeps the name and records an activity.
   */
  public function testValidContactChange(): void {
    $contactID = $this->createContact(['contact_type' => 'Individual', 'first_name' => 'Really an Org', 'email_primary.email' => 'arealliveperson@example.com']);
    $this->mockLoggedInUser();
    CRM_Core_Config::singleton()->userPermissionClass->permissions = ['Change CiviCRM contact type', 'access CiviCRM', 'edit all contacts'];

    $this->changeContactType($contactID, ['contact_type' => 'Organization']);

    $this->assertEquals('Really an Org', $this->getContact($contactID, ['addressee_display'])['addressee_display']);
    $activity = Activity::get(FALSE)
      ->addSelect('details', 'subject')
      ->addWhere('target_contact_id', 'CONTAINS', $contactID)
      ->execute()
      ->single();
    $this->assertEquals('Data lost by the change : first_name -> Really an Org', $activity['details']);
    $this->assertEquals('Contact type changed from Individual to Organization', $activity['subject']);
  }

  /**
   * Test that an organization changed to an individual gets the individual default greetings.
   */
  public function testChangeToIndividualSetsDefaultGreetings(): void {
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Really a person']);
    $this->mockLoggedInUser();
    CRM_Core_Config::singleton()->userPermissionClass->permissions = ['Change CiviCRM contact type', 'access CiviCRM', 'edit all contacts'];

    $this->changeContactType($contactID, ['contact_type' => 'Individual', 'first_name' => 'Really', 'last_name' => 'Person']);

    $contact = $this->getContact($contactID, ['email_greeting_id', 'postal_greeting_id', 'addressee_id']);
    foreach (['email_greeting', 'postal_greeting', 'addressee'] as $greeting) {
      $default = OptionValue::get(FALSE)
        ->addSelect('value')
        ->addWhere('option_group_id:name', '=', $greeting)
        ->addWhere('is_default', '=', TRUE)
        ->addWhere('filter', '=', 1)
        ->execute()
        ->single()['value'];
      $this->assertEquals($default, $contact[$greeting . '_id'], $greeting);
    }
  }

  /**
   * Test that greetings passed with the change are kept.
   */
  public function testPassedGreetingIsKept(): void {
    $greeting = $this->getGreetingValue('email_greeting', [['is_default', '=', FALSE], ['filter', '=', 1]]);
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Acme Ltd']);
    $this->mockLoggedInUser();
    $this->changeContactType($contactID, ['contact_type' => 'Individual', 'email_greeting_id' => $greeting]);

    $this->assertEquals($greeting, $this->getContact($contactID, ['email_greeting_id'])['email_greeting_id']);
  }

  /**
   * Test that a custom greeting text, with or without the Customized id, can be passed with the change.
   *
   * @dataProvider withIdProvider
   */
  public function testPassedCustomGreetingIsKept(bool $withId): void {
    $customized = $this->getGreetingValue('addressee', [['name', '=', 'Customized']]);
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Acme Ltd']);
    $this->mockLoggedInUser();
    $this->changeContactType($contactID, ['contact_type' => 'Individual', 'addressee_custom' => 'Dr. Jane Example'] + ($withId ? ['addressee_id' => $customized] : []));

    $contact = $this->getContact($contactID, ['addressee_id', 'addressee_custom']);
    $this->assertEquals($customized, $contact['addressee_id']);
    $this->assertEquals('Dr. Jane Example', $contact['addressee_custom']);
  }

  /**
   * Test that a custom greeting text dropped by the change is recorded in the activity.
   *
   * @dataProvider withIdProvider
   */
  public function testDroppedCustomGreetingIsRecorded(bool $withId): void {
    $customized = $this->getGreetingValue('addressee', [['name', '=', 'Customized']]);
    $default = $this->getGreetingValue('addressee', [['is_default', '=', TRUE], ['filter', '=', 1]]);
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Acme Ltd', 'addressee_id' => $customized, 'addressee_custom' => 'The Acme team']);
    $this->mockLoggedInUser();
    $this->changeContactType($contactID, ['contact_type' => 'Individual'] + ($withId ? ['addressee_id' => $default] : []));

    $details = Activity::get(FALSE)
      ->addSelect('details')
      ->addWhere('target_contact_id', 'CONTAINS', $contactID)
      ->addWhere('activity_type_id:name', '=', 'contact_type_changed')
      ->execute()
      ->single()['details'];
    $this->assertStringContainsString('addressee_custom -> The Acme team', $details);
    $this->assertNull($this->getContact($contactID, ['addressee_custom'])['addressee_custom']);
  }

  public static function withIdProvider(): array {
    return ['without id' => [FALSE], 'with id' => [TRUE]];
  }

  /**
   * Get the value of the first greeting option matching the conditions.
   */
  protected function getGreetingValue(string $optionGroup, array $where): string {
    return OptionValue::get(FALSE)
      ->addSelect('value')
      ->setWhere(array_merge([['option_group_id:name', '=', $optionGroup]], $where))
      ->setLimit(1)
      ->execute()
      ->single()['value'];
  }

  /**
   * Test that the all-contacts to all contacts relationship type does not block change.
   */
  public function testValidContactChangeWithChangeableRelationship(): void {
    $contactAID = $this->createContact(['contact_type' => 'Individual', 'first_name' => 'Really an Org', 'email_primary.email' => 'arealliveperson@example.com']);
    $contactBID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Just an Org', 'email_primary.email' => 'anorg@example.com']);
    $this->mockLoggedInUser();

    $relationshipTypeID = RelationshipType::save(FALSE)
      ->addRecord([
        'name_a_b' => 'contact of',
        'name_b_a' => 'contact to',
        'contact_type_a' => NULL,
        'contact_type_b' => NULL,
      ])
      ->setMatch(['name_a_b', 'name_b_a'])
      ->execute()
      ->first()['id'];
    Relationship::create(FALSE)
      ->setValues(['contact_id_a' => $contactAID, 'contact_id_b' => $contactBID, 'relationship_type_id' => $relationshipTypeID])
      ->execute();
    // Clear cache.
    unset(\Civi::$statics['CRM_Contacteditor_ChangeContactType']);

    $this->changeContactType($contactAID, ['contact_type' => 'Organization']);
    $this->assertEquals('Organization', $this->getContact($contactAID, ['contact_type'])['contact_type']);
  }

  /**
   * Test that a user without the change permission cannot change the type.
   */
  public function testNoPermissionForContactChange(): void {
    $contactID = $this->createContact(['contact_type' => 'Individual', 'first_name' => 'Really an Org', 'email_primary.email' => 'arealliveperson@example.com']);
    $this->mockLoggedInUser();
    // Enough to pass the API authorization, which runs before the extension's check.
    CRM_Core_Config::singleton()->userPermissionClass->permissions = ['access CiviCRM', 'add contacts', 'edit all contacts'];

    $this->expectException(CRM_Core_Exception::class);
    $this->expectExceptionMessage('You do have not permission to change the contact type');
    $this->changeContactType($contactID, ['contact_type' => 'Organization', 'check_permissions' => 1]);
  }

  /**
   * Test that fields of the old type are cleared and all name parts move to the new name.
   */
  public function testFieldsOfTheOldTypeAreCleared(): void {
    $contactID = $this->createContact([
      'contact_type' => 'Individual',
      'first_name' => 'Ada',
      'middle_name' => 'Maria',
      'last_name' => 'Example',
      'nick_name' => 'Addy',
      'job_title' => 'Engineer',
      'gender_id' => 1,
      'formal_title' => 'Dr.',
    ]);
    $this->mockLoggedInUser();
    $this->changeContactType($contactID, ['contact_type' => 'Organization']);

    $contact = $this->getContact($contactID, ['organization_name', 'first_name', 'middle_name', 'last_name', 'nick_name', 'job_title', 'gender_id', 'formal_title']);
    $this->assertEquals('Ada Maria Example', $contact['organization_name']);
    $this->assertEquals('Addy', $contact['nick_name']);
    foreach (['first_name', 'middle_name', 'last_name', 'job_title', 'gender_id', 'formal_title'] as $field) {
      $this->assertEmpty($contact[$field], $field);
    }
  }

  /**
   * Test that a name passed for the new type is not mixed with the old name.
   */
  public function testPassedNameTakesPreference(): void {
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Acme Ltd', 'legal_name' => 'Acme Limited']);
    $this->mockLoggedInUser();
    $this->changeContactType($contactID, ['contact_type' => 'Individual', 'first_name' => 'Jane']);

    $contact = $this->getContact($contactID, ['first_name', 'last_name', 'organization_name', 'legal_name', 'display_name']);
    $this->assertEquals('Jane', $contact['first_name']);
    $this->assertEmpty($contact['last_name']);
    $this->assertEmpty($contact['organization_name']);
    $this->assertEmpty($contact['legal_name']);
    $this->assertEquals('Jane', $contact['display_name']);
  }

  /**
   * Test that the APIv3 'null' marker does not count as a passed name.
   */
  public function testNullMarkerIsNoValue(): void {
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Acme Ltd']);
    $this->mockLoggedInUser();
    $this->changeContactType($contactID, ['contact_type' => 'Individual', 'first_name' => 'null']);

    $contact = $this->getContact($contactID, ['contact_type', 'first_name', 'last_name']);
    $this->assertEquals('Individual', $contact['contact_type']);
    $this->assertEmpty($contact['first_name']);
    $this->assertEquals('Acme Ltd', $contact['last_name']);
  }

  /**
   * Test that a contact without name parts keeps its display name.
   */
  public function testContactWithoutNameKeepsDisplayName(): void {
    $contactID = $this->createContact(['contact_type' => 'Individual', 'email_primary.email' => 'noname@example.org']);
    $this->mockLoggedInUser();
    $this->changeContactType($contactID, ['contact_type' => 'Organization']);

    $contact = $this->getContact($contactID, ['organization_name', 'display_name']);
    $this->assertEquals('noname@example.org', $contact['organization_name']);
    $this->assertEquals('noname@example.org', $contact['display_name']);
  }

  /**
   * Test that a subtype passed with the change is refused.
   */
  public function testSubtypeInTheRequestIsRefused(): void {
    ContactType::create(FALSE)
      ->setValues(['name' => 'Contacteditor_Test', 'label' => 'Contacteditor test', 'parent_id:name' => 'Individual'])
      ->execute();
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Org']);
    $this->mockLoggedInUser();

    $this->expectException(CRM_Core_Exception::class);
    $this->expectExceptionMessage('Contact type cannot be changed if subtype is not empty');
    $this->changeContactType($contactID, ['contact_type' => 'Individual', 'contact_sub_type' => 'Contacteditor_Test']);
  }

  /**
   * Test that zero and multi-record custom values of the old type block the change.
   *
   * @dataProvider customDataProvider
   */
  public function testCustomDataOfTheOldTypeBlocksChange(string $groupName, string $sqlType, $value, bool $isMultiple): void {
    $field = CustomField::get(FALSE)
      ->addSelect('column_name', 'custom_group_id.table_name')
      ->addWhere('custom_group_id.name', '=', $groupName)
      ->execute()
      ->single();
    $contactID = $this->createContact(['contact_type' => 'Individual', 'first_name' => 'Has', 'last_name' => 'Data']);
    $rows = $isMultiple ? '(%1, %2), (%1, NULL)' : '(%1, %2)';
    CRM_Core_DAO::executeQuery(
      "INSERT INTO {$field['custom_group_id.table_name']} (entity_id, {$field['column_name']}) VALUES $rows",
      [1 => [$contactID, 'Integer'], 2 => [$value, $sqlType]]
    );
    $this->mockLoggedInUser();

    $this->expectException(CRM_Core_Exception::class);
    $this->expectExceptionMessage('The contact has custom data that is not valid for the new type.');
    $this->changeContactType($contactID, ['contact_type' => 'Organization']);
  }

  public static function customDataProvider(): array {
    return [
      'boolean no' => ['Contacteditor_Boolean', 'Integer', 0, FALSE],
      'multi-record' => ['Contacteditor_Multiple', 'String', 'filled', TRUE],
    ];
  }

  /**
   * Custom groups for Individuals, created with the schema so transactions roll back their data.
   */
  public static function createCustomGroups(): void {
    $groups = [
      'Contacteditor_Boolean' => [FALSE, 'Boolean', 'Radio'],
      'Contacteditor_Multiple' => [TRUE, 'String', 'Text'],
    ];
    foreach ($groups as $name => [$isMultiple, $dataType, $htmlType]) {
      $groupID = CustomGroup::create(FALSE)
        ->setValues(['name' => $name, 'title' => $name, 'extends' => 'Individual', 'is_multiple' => $isMultiple, 'style' => $isMultiple ? 'Tab' : 'Inline'])
        ->execute()
        ->first()['id'];
      CustomField::create(FALSE)
        ->setValues(['custom_group_id' => $groupID, 'label' => 'Value', 'data_type' => $dataType, 'html_type' => $htmlType])
        ->execute();
    }
  }

  /**
   * Test that a household with a primary contact cannot become an organization.
   */
  public function testHouseholdWithPrimaryContactIsRefused(): void {
    $headID = $this->createContact(['contact_type' => 'Individual', 'first_name' => 'Head', 'last_name' => 'Of House']);
    $householdID = $this->createContact(['contact_type' => 'Household', 'household_name' => 'House', 'primary_contact_id' => $headID]);
    $this->mockLoggedInUser();

    $this->expectException(CRM_Core_Exception::class);
    $this->expectExceptionMessage('The contact has one or more relationships that are not valid for the new type');
    $this->changeContactType($householdID, ['contact_type' => 'Organization']);
  }

  /**
   * Test that relationship types beyond the first 25 are known.
   */
  public function testRelationshipOfAnyGenericTypeAllowsChange(): void {
    $individualID = $this->createContact(['contact_type' => 'Individual', 'first_name' => 'Many', 'last_name' => 'Types']);
    $otherID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Other']);
    $records = [];
    for ($i = 1; $i <= 30; $i++) {
      $records[] = ['name_a_b' => "generic $i of", 'name_b_a' => "generic $i to", 'contact_type_a' => NULL, 'contact_type_b' => NULL];
    }
    $relationshipTypeID = RelationshipType::save(FALSE)->setRecords($records)->execute()->last()['id'];
    Relationship::create(FALSE)
      ->setValues(['contact_id_a' => $individualID, 'contact_id_b' => $otherID, 'relationship_type_id' => $relationshipTypeID])
      ->execute();
    $this->mockLoggedInUser();

    $this->changeContactType($individualID, ['contact_type' => 'Organization']);
    $this->assertEquals('Organization', $this->getContact($individualID, ['contact_type'])['contact_type']);
  }

  /**
   * Test that an employer id left without its relationship is cleared with the other individual fields.
   */
  public function testStaleEmployerIsCleared(): void {
    $employerID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Old employer']);
    $personID = $this->createContact(['contact_type' => 'Individual', 'first_name' => 'Ex', 'last_name' => 'Employee']);
    // Set directly, so there is no employer relationship to block the change.
    CRM_Core_DAO::setFieldValue('CRM_Contact_DAO_Contact', $personID, 'employer_id', $employerID);
    $this->mockLoggedInUser();
    $this->changeContactType($personID, ['contact_type' => 'Organization']);

    $this->assertNull(CRM_Core_DAO::getFieldValue('CRM_Contact_DAO_Contact', $personID, 'employer_id'));
  }

  /**
   * Test that a change without a logged in user is recorded as by the domain contact.
   */
  public function testChangeWithoutLoggedInUser(): void {
    CRM_Core_Session::singleton()->set('userID', NULL);
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Acme Ltd']);
    $this->changeContactType($contactID, ['contact_type' => 'Individual']);

    $source = ActivityContact::get(FALSE)
      ->addSelect('contact_id')
      ->addWhere('activity_id.activity_type_id:name', '=', 'contact_type_changed')
      ->addWhere('activity_id.target_contact_id', 'CONTAINS', $contactID)
      ->addWhere('record_type_id:name', '=', 'Activity Source')
      ->execute()
      ->single();
    $this->assertEquals(CRM_Core_BAO_Domain::getDomain()->contact_id, $source['contact_id']);
  }

  /**
   * Test that running hook_civicrm_config again does not add a second listener.
   */
  public function testListenerIsRegisteredOnce(): void {
    $listener = ['CRM_Contacteditor_ChangeContactType', 'validate'];
    $config = CRM_Core_Config::singleton();
    contacteditor_civicrm_config($config);
    contacteditor_civicrm_config($config);
    $this->assertCount(1, array_keys(Civi::dispatcher()->getListeners('civi.api.prepare'), $listener, TRUE));

    // A dispatcher without the listener, as after a re-init, gets it again.
    Civi::dispatcher()->removeListener('civi.api.prepare', $listener);
    contacteditor_civicrm_config($config);
    $this->assertCount(1, array_keys(Civi::dispatcher()->getListeners('civi.api.prepare'), $listener, TRUE));
  }

  /**
   * Test that the form names the contact, escaped, and changes the type.
   */
  public function testFormChangesType(): void {
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => '<b>Acme</b>']);
    $this->mockLoggedInUser();
    CRM_Core_Config::singleton()->userPermissionClass->permissions = ['access CiviCRM', 'Change CiviCRM contact type', 'view all contacts', 'edit all contacts', 'add contacts'];

    $form = $this->getTestForm('CRM_Contacteditor_Form_ContactTypeChange', ['contact_type' => 'Individual'], ['contact_id' => $contactID])->processForm();
    $this->assertEquals('Change contact type for &lt;b&gt;Acme&lt;/b&gt;', $form->getTemplateVariable('introText'));
    $this->assertEquals('Individual', $this->getContact($contactID, ['contact_type'])['contact_type']);
  }

  /**
   * Test that the form refuses contacts the user may not edit.
   */
  public function testFormRespectsContactPermissions(): void {
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Acme Ltd']);
    $this->mockLoggedInUser();
    CRM_Core_Config::singleton()->userPermissionClass->permissions = ['access CiviCRM', 'Change CiviCRM contact type'];
    CRM_Core_Session::singleton()->getStatus(TRUE);

    try {
      $this->getTestForm('CRM_Contacteditor_Form_ContactTypeChange', ['contact_type' => 'Individual'], ['contact_id' => $contactID])->processForm();
      $this->fail('The form should redirect a user without edit permission.');
    }
    catch (CRM_Core_Exception_PrematureExitException $e) {
      $this->assertStringContainsString('You do not have permission to edit this contact.', CRM_Core_Session::singleton()->getStatus(TRUE)[0]['text'] ?? '');
    }
    $this->assertEquals('Organization', $this->getContact($contactID, ['contact_type'])['contact_type']);
  }

  /**
   * Test that the form changes the type and returns to the contact.
   */
  public function testFormReturnsToTheContact(): void {
    $contactID = $this->createContact(['contact_type' => 'Organization', 'organization_name' => 'Acme Ltd']);
    $this->mockLoggedInUser();

    $form = $this->getTestForm('CRM_Contacteditor_Form_ContactTypeChange', ['contact_type' => 'Individual'], ['contact_id' => $contactID])->processForm();
    $this->assertEquals('Individual', $this->getContact($contactID, ['contact_type'])['contact_type']);
    $this->assertEquals(CRM_Utils_System::url('civicrm/contact/view', ['reset' => 1, 'cid' => $contactID]), $form->getValueSetOnForm('civicrmDestination'));
  }

  /**
   * Change the contact type.
   *
   * This stays on APIv3 Contact.create as that is the call the extension
   * listens for (civi.api.prepare).
   *
   * @throws \CRM_Core_Exception
   */
  protected function changeContactType(int $contactID, array $params): void {
    civicrm_api3('Contact', 'create', ['id' => $contactID] + $params);
  }

  /**
   * Create a contact, returning the ID.
   */
  protected function createContact(array $values): int {
    return Contact::create(FALSE)->setValues($values)->execute()->first()['id'];
  }

  /**
   * Get a contact's values.
   */
  protected function getContact(int $contactID, array $select): array {
    return Contact::get(FALSE)
      ->setSelect($select)
      ->addWhere('id', '=', $contactID)
      ->execute()
      ->single();
  }

  /**
   * Mock a logged in user, the source contact for the activity.
   */
  protected function mockLoggedInUser(): void {
    $contactID = $this->createContact(['contact_type' => 'Individual', 'email_primary.email' => 'email@example.org']);
    CRM_Core_Session::singleton()->set('userID', $contactID);
  }

}
