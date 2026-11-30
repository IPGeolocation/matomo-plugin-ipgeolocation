"""Writes the small test databases in tests/ci/fixtures, used by tests/ci/file-checks.php.

Every network is a documentation range (RFC 5737 for IPv4, RFC 3849 for IPv6), every AS number is a
documentation number (RFC 5398) and every value is invented, so the files contain no real IP data.
Database types, field names and value types match the IPGeolocation.io MMDB files.

Usage: pip install mmdb-writer && python tests/ci/make-fixtures.py
"""
import os

from mmdb_writer import MMDBWriter
from netaddr import IPSet

OUT = os.path.join(os.path.dirname(os.path.abspath(__file__)), 'fixtures')


def write(name, database_type, description, records, languages=None):
    writer = MMDBWriter(ip_version=6, ipv4_compatible=True, database_type=database_type,
                        languages=languages or [], description={'en': description}, int_type='u32')
    for network, record in records.items():
        writer.insert_network(IPSet([network]), record)
    writer.to_db_file(os.path.join(OUT, name))


def location(country, country_name, continent, continent_name, state, state_name, city, lat, lon, zipcode, isp, asn, zone):
    return {
        'location': {
            'country': {'code2': country, 'name': {'en': country_name},
                        'continent': {'code': continent, 'name': {'en': continent_name}}},
            'state': {'code': state, 'name': {'en': state_name}},
            'city': {'name': {'en': city}},
            'coordinates': {'latitude': lat, 'longitude': lon},
            'zipcode': zipcode,
        },
        'isp': isp, 'as_organization': isp, 'asn': asn, 'connection_type': 'Fiber', 'time_zone': zone,
    }


def security(threat_score, **flags):
    record = {
        'bot_confidence_score': 0, 'bot_last_seen': '', 'bot_operator_name': '', 'bot_type': '',
        'cloud_provider_name': '', 'corporate_gateway_provider_name': '', 'corporate_gateway_type': '',
        'proxy_confidence_score': 0, 'proxy_days_seen_30d': 0, 'proxy_days_seen_7d': 0, 'proxy_last_seen': '',
        'proxy_provider_count_30d': 0, 'proxy_provider_names': [], 'relay_provider_name': '',
        'threat_score': threat_score, 'vpn_confidence_score': 0, 'vpn_last_seen': '', 'vpn_provider_names': [],
    }
    for flag in ('anonymous', 'bot', 'cloud_provider', 'corporate_gateway', 'known_attacker', 'known_good_bot',
                 'proxy', 'relay', 'residential_proxy', 'spam', 'tor', 'vpn'):
        record['is_' + flag] = 'true' if flags.get(flag) else 'false'
    return record


os.makedirs(OUT, exist_ok=True)

write('location.mmdb', 'ipgeolocation.io Database', 'Test location database (invented data)', {
    '192.0.2.0/24': location('NL', 'Netherlands', 'EU', 'Europe', 'NL-NH', 'North Holland', 'Amsterdam',
                             '52.37403', '4.88969', '1012', 'Example Fiber B.V.', '64500', 'Europe/Amsterdam'),
    '2001:db8::/32': location('DE', 'Germany', 'EU', 'Europe', 'DE-BE', 'Berlin', 'Berlin',
                              '52.52437', '13.41053', '10178', 'Example IPv6 GmbH', '64501', 'Europe/Berlin'),
}, languages=['en'])

# two releases of the same product: the second one has different threat scores
write('security.mmdb', 'ipgeolocation.io IP-Security Database', 'Test IP Security database, release 1 (invented data)', {
    '198.51.100.0/24': security(45, anonymous=True, tor=True),
    '203.0.113.0/24': security(30, anonymous=True, vpn=True),
})
write('security-new.mmdb', 'ipgeolocation.io IP-Security Database', 'Test IP Security database, release 2 (invented data)', {
    '198.51.100.0/24': security(60, anonymous=True, tor=True),
    '203.0.113.0/24': security(35, anonymous=True, vpn=True),
})

write('hosting.mmdb', 'ipgeolocation.io IP Hosting Database', 'Test IP Hosting database (invented data)', {
    '192.0.2.128/25': {'hosting_provider': 'Example Hosting Ltd.'},
})

# a file of another vendor, which the plugin must skip
write('other-vendor.mmdb', 'GeoLite2-City', 'Test file of another vendor', {
    '192.0.2.0/24': {'country': {'iso_code': 'NL'}},
})
