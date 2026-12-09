-- 目标地址归并成「站点」、来源地址归并成网段用的宏。
-- 域名按最后两段算一个站点；国家域名下面是 co、com、net 这类通用二级域时按最后三段。
-- 这是粗略的规则，没有用公共后缀表：foo.github.io 会并进 github.io。

CREATE OR REPLACE MACRO is_ipv4(h) AS regexp_full_match(h, '[0-9]{1,3}(\.[0-9]{1,3}){3}');

CREATE OR REPLACE MACRO ipv6_groups(ip) AS (
    CASE
        WHEN contains(ip, '::') THEN list_concat(
            CASE WHEN split_part(ip, '::', 1) = '' THEN []::VARCHAR[] ELSE string_split(split_part(ip, '::', 1), ':') END,
            list_resize(
                []::VARCHAR[],
                greatest(
                    0,
                    8 - CASE WHEN split_part(ip, '::', 1) = '' THEN 0 ELSE len(string_split(split_part(ip, '::', 1), ':')) END
                      - CASE WHEN split_part(ip, '::', 2) = '' THEN 0 ELSE len(string_split(split_part(ip, '::', 2), ':')) END
                ),
                '0'
            ),
            CASE WHEN split_part(ip, '::', 2) = '' THEN []::VARCHAR[] ELSE string_split(split_part(ip, '::', 2), ':') END
        )
        ELSE string_split(ip, ':')
    END
);

CREATE OR REPLACE MACRO ipv6_net(ip) AS (
    array_to_string(
        list_transform(
            list_slice(ipv6_groups(lower(split_part(ip, '%', 1))), 1, 3),
            lambda g: CASE WHEN ltrim(g, '0') = '' THEN '0' ELSE ltrim(g, '0') END
        ),
        ':'
    ) || '::/48'
);

-- IPv4 归到 /24，IPv6 归到 /48。
CREATE OR REPLACE MACRO net_of(ip) AS (
    CASE
        WHEN ip IS NULL OR ip = '' THEN '(empty)'
        WHEN is_ipv4(ip) THEN regexp_replace(ip, '\.[0-9]+$', '.0/24')
        WHEN contains(ip, ':') THEN ipv6_net(ip)
        ELSE ip
    END
);

CREATE OR REPLACE MACRO domain_site(h) AS (
    CASE
        WHEN len(string_split(h, '.')) <= 2 THEN h
        WHEN len(string_split(h, '.')[-1]) = 2
            AND list_contains(
                ['co', 'com', 'net', 'org', 'gov', 'edu', 'ac', 'or', 'ne', 'go', 'mil', 'gob', 'nom', 'ltd', 'plc', 'sch', 'idv'],
                string_split(h, '.')[-2]
            )
            THEN array_to_string(string_split(h, '.')[-3:], '.')
        ELSE array_to_string(string_split(h, '.')[-2:], '.')
    END
);

CREATE OR REPLACE MACRO site_of(h) AS (
    CASE
        WHEN h IS NULL OR h = '' THEN '(empty)'
        WHEN is_ipv4(h) OR contains(h, ':') THEN net_of(h)
        ELSE domain_site(lower(h))
    END
);
