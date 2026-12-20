"""Optional developer test: python3 -m pip install jsonschema, then run this file."""
import copy
import json
from pathlib import Path
import unittest
from jsonschema import Draft202012Validator, FormatChecker

ROOT = Path(__file__).resolve().parents[2]
DIR = ROOT / 'public/assets/schema/0.8'
SCHEMA = json.loads((DIR / 'profile.schema.json').read_text(encoding='utf-8'))
VALIDATOR = Draft202012Validator(SCHEMA, format_checker=FormatChecker())
PERSON = json.loads((DIR / 'person.example.json').read_text(encoding='utf-8'))
ORGANIZATION = json.loads((DIR / 'organization.example.json').read_text(encoding='utf-8'))


class SchemaTest(unittest.TestCase):
    def test_schema_is_valid_draft_2020_12(self):
        Draft202012Validator.check_schema(SCHEMA)

    def test_examples(self):
        for document in (PERSON, ORGANIZATION, json.loads((ROOT / 'public/examples/nora-winter.json').read_text())):
            with self.subTest(profile=document['id']):
                VALIDATOR.validate(document)

    def test_minimal_public_envelope(self):
        document = {key: PERSON[key] for key in SCHEMA['required']}
        VALIDATOR.validate(document)
        document.update(firstName='', lastName='', displayName=document['handle'])
        VALIDATOR.validate(document)

    def test_additive_compatibility(self):
        document = copy.deepcopy(PERSON)
        document['futureField'] = {'example': True}
        document['extensions']['career']['futureOptionalField'] = 'example'
        VALIDATOR.validate(document)

    def test_missing_common_fields_and_wrong_version(self):
        for key in SCHEMA['required']:
            with self.subTest(field=key):
                document = copy.deepcopy(PERSON)
                del document[key]
                self.assertFalse(VALIDATOR.is_valid(document))
        self.assertFalse(VALIDATOR.is_valid(dict(PERSON, schemaVersion='1.0')))

    def test_identity_types(self):
        self.assertFalse(VALIDATOR.is_valid(dict(PERSON, id=ORGANIZATION['id'])))
        self.assertFalse(VALIDATOR.is_valid(dict(ORGANIZATION, id=PERSON['id'])))
        self.assertFalse(VALIDATOR.is_valid(dict(PERSON, profileType='unknown')))
        self.assertFalse(VALIDATOR.is_valid(dict(PERSON, handle='Invalid Handle')))
        document = copy.deepcopy(ORGANIZATION)
        del document['name']
        self.assertFalse(VALIDATOR.is_valid(document))
        self.assertFalse(VALIDATOR.is_valid(dict(ORGANIZATION, firstName='Nora')))

    def test_type_specific_extensions(self):
        document = copy.deepcopy(PERSON)
        document['extensions']['team'] = ORGANIZATION['extensions']['team']
        self.assertFalse(VALIDATOR.is_valid(document))
        document = copy.deepcopy(ORGANIZATION)
        document['extensions']['interests'] = PERSON['extensions']['interests']
        self.assertFalse(VALIDATOR.is_valid(document))

    def test_nested_contact_data(self):
        document = copy.deepcopy(PERSON)
        document['emails'][0]['address'] = 'not-an-email'
        self.assertFalse(VALIDATOR.is_valid(document))
        document = copy.deepcopy(PERSON)
        document['phones'][0]['number'] = 123
        self.assertFalse(VALIDATOR.is_valid(document))
        document = copy.deepcopy(PERSON)
        document['links'][0]['url'] = 'javascript:alert(1)'
        self.assertFalse(VALIDATOR.is_valid(document))

    def test_wallet_and_proof_shapes(self):
        wallet = {'id': 'w-1', 'provider': 'bitcoin', 'label': 'Bitcoin (BTC)', 'address': 'fictional', 'currency': 'BTC', 'network': 'bitcoin-mainnet'}
        VALIDATOR.validate(dict(PERSON, wallets=[wallet]))
        del wallet['address']
        self.assertFalse(VALIDATOR.is_valid(dict(PERSON, wallets=[wallet])))
        proof = {'id':'proof-1','kind':'linkedin','label':'LinkedIn','subject':'LinkedIn account','verifiedAt':'2026-12-01T10:00:00+00:00','expiresAt':'2027-06-01T10:00:00+00:00','profileLink':'https://www.linkedin.com/in/example/','profileLinkSource':'self_published'}
        VALIDATOR.validate(dict(PERSON, proofs=[proof]))
        del proof['profileLinkSource']
        self.assertFalse(VALIDATOR.is_valid(dict(PERSON, proofs=[proof])))

    def test_known_internal_top_level_fields_not_part_of_contract(self):
        for field in ('visibility', 'password', 'draftData'):
            self.assertFalse(VALIDATOR.is_valid(dict(PERSON, **{field: 'not public data'})))


if __name__ == '__main__':
    unittest.main()
