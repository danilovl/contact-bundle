<?php declare(strict_types=1);

namespace Danilovl\ContactBundle\Service\VCard;

use DateTimeZone;
use Danilovl\ContactBundle\Entity\{
    Contact,
    ContactAddress,
    ContactDate,
    ContactValue
};
use Danilovl\ContactBundle\Model\{
    ContactValueKind,
    DataUri
};
use Danilovl\ContactBundle\Service\ContactNameFormatter;

class VCardWriter
{
    private const string LINE_BREAK = "\r\n";

    private const string FAVORITE_PROPERTY = 'X-DANILOVL-FAVORITE';

    private int $itemIndex = 0;

    /**
     * @var list<string>
     */
    private array $lines = [];

    public function __construct(private readonly ContactNameFormatter $nameFormatter) {}

    /**
     * @param iterable<Contact> $contacts
     */
    public function writeAll(iterable $contacts): string
    {
        $result = '';
        foreach ($contacts as $contact) {
            $result .= $this->write($contact);
        }

        return $result;
    }

    public function write(Contact $contact): string
    {
        $this->itemIndex = 0;
        $this->lines = [];

        $this->addLine('BEGIN:VCARD');
        $this->addLine('VERSION:3.0');
        $this->addLine('PRODID:-//danilovl//contact-bundle//EN');

        $this->writeIdentity($contact);
        $this->writeName($contact);
        $this->writeOrganization($contact);
        $this->writeValues($contact);
        $this->writeAddresses($contact);
        $this->writeDates($contact);
        $this->writeOther($contact);

        $this->addLine('END:VCARD');

        $foldedLines = array_map(VCardText::fold(...), $this->lines);

        return implode(self::LINE_BREAK, $foldedLines) . self::LINE_BREAK;
    }

    private function writeIdentity(Contact $contact): void
    {
        $uid = $contact->getUid();
        if ($uid !== null) {
            $uidLine = 'UID:' . VCardText::escape($uid);
            $this->addLine($uidLine);
        }

        $updatedAt = $contact->getUpdatedAt();
        $utcUpdatedAt = $updatedAt->setTimezone(new DateTimeZone('UTC'));
        $revLine = 'REV:' . $utcUpdatedAt->format('Ymd\THis\Z');
        $this->addLine($revLine);
    }

    private function writeName(Contact $contact): void
    {
        $nameParts = [
            $contact->getLastName(),
            $contact->getFirstName(),
            $contact->getMiddleName(),
            $contact->getPrefix(),
            $contact->getSuffix()
        ];
        $escapedNameParts = array_map(VCardText::escape(...), $nameParts);
        $nameLine = 'N:' . implode(';', $escapedNameParts);
        $this->addLine($nameLine);

        $displayName = $this->nameFormatter->getDisplayName($contact);
        $displayNameLine = 'FN:' . VCardText::escape($displayName);
        $this->addLine($displayNameLine);

        $nickname = $contact->getNickname();
        if ($nickname !== null) {
            $nicknameLine = 'NICKNAME:' . VCardText::escape($nickname);
            $this->addLine($nicknameLine);
        }

        $birthday = $contact->getBirthday();
        if ($birthday !== null) {
            $birthdayLine = 'BDAY:' . $birthday;
            $this->addLine($birthdayLine);
        }
    }

    private function writeOrganization(Contact $contact): void
    {
        $company = $contact->getCompany();
        $department = $contact->getDepartment();

        if ($company !== null || $department !== null) {
            $company = VCardText::escape($company);
            $department = VCardText::escape($department);
            $organization = $department === '' ? $company : $company . ';' . $department;

            $organizationLine = 'ORG:' . $organization;
            $this->addLine($organizationLine);
        }

        $jobTitle = $contact->getJobTitle();
        if ($jobTitle !== null) {
            $jobTitleLine = 'TITLE:' . VCardText::escape($jobTitle);
            $this->addLine($jobTitleLine);
        }
    }

    private function writeValues(Contact $contact): void
    {
        $values = $contact->getValues();

        foreach ($values as $value) {
            match ($value->getKind()) {
                ContactValueKind::EMAIL => $this->writeTypedValue('EMAIL', ['INTERNET'], $value),
                ContactValueKind::PHONE => $this->writeTypedValue('TEL', [], $value),
                ContactValueKind::URL => $this->writeLabeledValue('URL', $value->getValue(), $value->getLabel()),
                ContactValueKind::MESSENGER => $this->writeMessenger($value),
                ContactValueKind::RELATION => $this->writeLabeledValue('X-ABRELATEDNAMES', $this->nameFormatter->getValueText($value), $value->getLabel())
            };
        }
    }

    /**
     * @param list<string> $baseTypes
     */
    private function writeTypedValue(string $property, array $baseTypes, ContactValue $value): void
    {
        $types = $baseTypes;
        $label = $value->getLabel();
        $standardType = $this->findStandardType($label);

        if ($standardType !== null) {
            $types[] = $standardType;
        }

        if ($value->isPrimary()) {
            $types[] = 'PREF';
        }

        $typeParameter = count($types) > 0 ? ';TYPE=' . implode(',', $types) : '';
        $escapedValue = VCardText::escape($value->getValue());

        if ($label === null || $standardType !== null) {
            $valueLine = $property . $typeParameter . ':' . $escapedValue;
            $this->addLine($valueLine);

            return;
        }

        $group = $this->nextGroup();
        $groupValueLine = $group . $property . $typeParameter . ':' . $escapedValue;
        $labelLine = $group . 'X-ABLabel:' . VCardText::escape($label);
        $this->addLine($groupValueLine);
        $this->addLine($labelLine);
    }

    private function writeMessenger(ContactValue $value): void
    {
        $label = $value->getLabel();
        $serviceParameter = $label === null ? '' : ';X-SERVICE-TYPE=' . $this->escapeParameter($label);
        $escapedValue = VCardText::escape($value->getValue());

        $messengerLine = 'IMPP' . $serviceParameter . ':' . $escapedValue;
        $this->addLine($messengerLine);
    }

    private function writeLabeledValue(string $property, string $value, ?string $label): void
    {
        $escapedValue = VCardText::escape($value);

        if ($label === null) {
            $valueLine = $property . ':' . $escapedValue;
            $this->addLine($valueLine);

            return;
        }

        $group = $this->nextGroup();
        $groupValueLine = $group . $property . ':' . $escapedValue;
        $labelLine = $group . 'X-ABLabel:' . VCardText::escape($label);
        $this->addLine($groupValueLine);
        $this->addLine($labelLine);
    }

    private function writeAddresses(Contact $contact): void
    {
        $addresses = $contact->getAddresses();

        foreach ($addresses as $address) {
            $this->writeAddress($address);
        }
    }

    private function writeAddress(ContactAddress $address): void
    {
        $parts = [
            '',
            $address->getExtended(),
            $address->getStreet(),
            $address->getCity(),
            $address->getRegion(),
            $address->getPostalCode(),
            $address->getCountry()
        ];
        $escapedParts = array_map(VCardText::escape(...), $parts);
        $addressValue = implode(';', $escapedParts);

        $label = $address->getLabel();
        $standardType = $this->findStandardType($label);

        if ($label === null || $standardType !== null) {
            $typeParameter = $standardType === null ? '' : ';TYPE=' . $standardType;
            $addressLine = 'ADR' . $typeParameter . ':' . $addressValue;
            $this->addLine($addressLine);

            return;
        }

        $group = $this->nextGroup();
        $groupAddressLine = $group . 'ADR:' . $addressValue;
        $labelLine = $group . 'X-ABLabel:' . VCardText::escape($label);
        $this->addLine($groupAddressLine);
        $this->addLine($labelLine);
    }

    private function writeDates(Contact $contact): void
    {
        $dates = $contact->getDates();

        foreach ($dates as $date) {
            $this->writeDate($date);
        }
    }

    private function writeDate(ContactDate $date): void
    {
        $label = $date->getLabel() ?? 'other';
        $group = $this->nextGroup();

        $dateLine = $group . 'X-ABDATE:' . $date->getDate();
        $labelLine = $group . 'X-ABLabel:' . VCardText::escape($label);
        $this->addLine($dateLine);
        $this->addLine($labelLine);
    }

    private function writeOther(Contact $contact): void
    {
        $notes = $contact->getNotes();
        if ($notes !== null) {
            $notesLine = 'NOTE:' . VCardText::escape($notes);
            $this->addLine($notesLine);
        }

        $tags = $contact->getTags();
        if (count($tags) > 0) {
            $escapedTags = array_map(VCardText::escape(...), $tags);
            $categoriesLine = 'CATEGORIES:' . implode(',', $escapedTags);
            $this->addLine($categoriesLine);
        }

        if ($contact->isFavorite()) {
            $favoriteLine = self::FAVORITE_PROPERTY . ':1';
            $this->addLine($favoriteLine);
        }

        $this->writeProfile($contact);

        $photo = $contact->getPhoto();
        $dataUri = $photo === null ? null : DataUri::parse($photo);
        if ($dataUri !== null) {
            $photoType = $dataUri->getVCardType();
            $photoLine = 'PHOTO;ENCODING=b;TYPE=' . $photoType . ':' . $dataUri->base64;
            $this->addLine($photoLine);
        }
    }

    private function writeProfile(Contact $contact): void
    {
        $gender = $contact->getGender();
        if ($gender !== null) {
            $genderLine = 'X-GENDER:' . $gender;
            $this->addLine($genderLine);
        }

        $pronouns = $contact->getPronouns();
        if ($pronouns !== null) {
            $pronounsLine = 'X-PRONOUNS:' . VCardText::escape($pronouns);
            $this->addLine($pronounsLine);
        }

        $language = $contact->getLanguage();
        if ($language !== null) {
            $languageLine = 'X-LANG:' . VCardText::escape($language);
            $this->addLine($languageLine);
        }

        $timezone = $contact->getTimezone();
        if ($timezone !== null) {
            $timezoneLine = 'TZ;VALUE=text:' . VCardText::escape($timezone);
            $this->addLine($timezoneLine);
        }

        $customFields = $contact->getCustomFields();
        foreach ($customFields as $field) {
            $customFieldLine = $field['key'] . ':' . VCardText::escape($field['value']);
            $this->addLine($customFieldLine);
        }
    }

    private function nextGroup(): string
    {
        $this->itemIndex++;

        return 'item' . $this->itemIndex . '.';
    }

    private function escapeParameter(string $value): string
    {
        $cleanValue = str_replace(['"', ';', ':', ','], ' ', $value);

        return mb_trim($cleanValue);
    }

    private function addLine(string $line): void
    {
        $this->lines[] = $line;
    }

    private function findStandardType(?string $label): ?string
    {
        if ($label === null) {
            return null;
        }

        $labelKey = mb_strtolower($label);

        return VCardLabelMap::LABEL_TO_TYPE[$labelKey] ?? null;
    }
}
