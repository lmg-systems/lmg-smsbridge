// Host tests of the SMS encoding: pio test -e native
#include <unity.h>
#include "../../src/sms_pdu.h"

using namespace smspdu;

static std::string rep(const std::string& s, int n) { std::string r; while (n--) r += s; return r; }

void setUp() {}
void tearDown() {}

static void test_single_gsm() {
    Split s = split(rep("a", 160));
    TEST_ASSERT_TRUE(s.ok && s.gsm);
    TEST_ASSERT_EQUAL(1, (int)s.parts.size());
}

static void test_gsm_split_161_and_400() {
    Split s = split(rep("a", 161));
    TEST_ASSERT_EQUAL(2, (int)s.parts.size());
    TEST_ASSERT_EQUAL(153, (int)s.parts[0].size());
    TEST_ASSERT_EQUAL(8, (int)s.parts[1].size());
    s = split(rep("a", 400));  // T3
    TEST_ASSERT_EQUAL(3, (int)s.parts.size());
    TEST_ASSERT_EQUAL(94, (int)s.parts[2].size());
}

static void test_unicode_single() {  // T2
    Split s = split("Olá! O seu código é 482913");
    TEST_ASSERT_TRUE(s.ok);
    TEST_ASSERT_FALSE(s.gsm);
    TEST_ASSERT_EQUAL(26, s.units);
    TEST_ASSERT_EQUAL(1, (int)s.parts.size());
}

static void test_unicode_75() {  // T4
    Split s = split(rep("ã", 75));
    TEST_ASSERT_FALSE(s.gsm);
    TEST_ASSERT_EQUAL(2, (int)s.parts.size());
    TEST_ASSERT_EQUAL(67 * 2, (int)s.parts[0].size());  // ã is 2 bytes in UTF-8
    TEST_ASSERT_EQUAL(8 * 2, (int)s.parts[1].size());
}

static void test_euro_not_cut() {  // T5
    Split s = split(rep("a", 152) + "€" + rep("a", 10));
    TEST_ASSERT_TRUE(s.gsm);
    TEST_ASSERT_EQUAL(164, s.units);
    TEST_ASSERT_EQUAL(2, (int)s.parts.size());
    TEST_ASSERT_EQUAL_STRING(rep("a", 152).c_str(), s.parts[0].c_str());
    TEST_ASSERT_EQUAL_STRING(("€" + rep("a", 10)).c_str(), s.parts[1].c_str());
}

static void test_emoji_not_cut() {
    Split s = split(rep("x", 66) + "😀" + "y");  // 66 + 2 + 1 = 69 units: one SMS
    TEST_ASSERT_EQUAL(1, (int)s.parts.size());
    s = split(rep("x", 66) + "😀" + rep("y", 5));  // 73 units: the emoji starts part 2
    TEST_ASSERT_EQUAL(2, (int)s.parts.size());
    TEST_ASSERT_EQUAL(66, (int)s.parts[0].size());
}

static void test_invalid_utf8() {
    TEST_ASSERT_FALSE(split("ab\xC3").ok);
    TEST_ASSERT_FALSE(split("\xED\xA0\x80").ok);  // surrogate
    TEST_ASSERT_FALSE(split("\xC0\xAF").ok);      // overlong
    TEST_ASSERT_TRUE(split("").ok);
    TEST_ASSERT_EQUAL(0, (int)split("").parts.size());
}

static void test_pdu_hellohello() {
    Pdu p;
    TEST_ASSERT_TRUE(buildSubmit("+351912345678", "hellohello", true, true, 0, 1, 1, p));
    TEST_ASSERT_EQUAL_STRING("0031000C915391214365870000A70AE8329BFD4697D9EC37", p.hex.c_str());
    TEST_ASSERT_EQUAL((int)(p.hex.size() - 2) / 2, p.tpduLen);
}

static void test_pdu_extension_char() {
    Pdu p;  // "€" = escape 0x1B + 0x65: 2 septets
    TEST_ASSERT_TRUE(buildSubmit("+351912345678", "€", true, false, 0, 1, 1, p));
    TEST_ASSERT_EQUAL_STRING("0011000C915391214365870000A7029B32", p.hex.c_str());
}

static void test_pdu_odd_digits_national() {
    Pdu p;
    TEST_ASSERT_TRUE(buildSubmit("12345", "A", true, false, 0, 1, 1, p));
    TEST_ASSERT_EQUAL_STRING("00110005812143F50000A70141", p.hex.c_str());
}

static void test_pdu_ucs2_multipart() {
    Pdu p;
    TEST_ASSERT_TRUE(buildSubmit("+351912345678", "ã", false, true, 7, 2, 2, p));
    // UDHI + SRR, UDL 8 = UDH (6) + one UTF-16 unit (2)
    TEST_ASSERT_EQUAL_STRING("0071000C915391214365870008A708050003070202" "00E3", p.hex.c_str());
}

static void test_pdu_gsm_multipart_padding() {
    Pdu p;  // UDH takes 7 septets (48 bits + 1 fill bit); "A" follows at bit 49
    TEST_ASSERT_TRUE(buildSubmit("+351912345678", "A", true, false, 1, 2, 1, p));
    TEST_ASSERT_EQUAL_STRING("0051000C915391214365870000A70805000301020182", p.hex.c_str());
}

static void test_pdu_rejects() {
    Pdu p;
    TEST_ASSERT_FALSE(buildSubmit("abc", "x", true, false, 0, 1, 1, p));
    TEST_ASSERT_FALSE(buildSubmit("", "x", true, false, 0, 1, 1, p));
    TEST_ASSERT_FALSE(buildSubmit("+351912345678", "ã", true, false, 0, 1, 1, p));  // not GSM
}

static void test_status_report() {
    // No SMSC (length 00), SMS-STATUS-REPORT, MR 14, recipient, two timestamps, status 0
    StatusReport r = parseStatusReport("0006" "0E" "0C91539121436587" "62217002740040" "62217002740040" "00");
    TEST_ASSERT_TRUE(r.ok);
    TEST_ASSERT_EQUAL(14, r.mr);
    TEST_ASSERT_EQUAL(0, r.status);
    // With an SMSC address, status 0x46 (permanent error)
    r = parseStatusReport("07915391000000F0" "0605" "0C91539121436587" "62217002740040" "62217002740040" "46");
    TEST_ASSERT_TRUE(r.ok);
    TEST_ASSERT_EQUAL(5, r.mr);
    TEST_ASSERT_EQUAL(0x46, r.status);
    TEST_ASSERT_FALSE(parseStatusReport("0011").ok);
    TEST_ASSERT_FALSE(parseStatusReport("zz").ok);
}

static void test_deliver_public_example() {
    Deliver d = parseDeliver("07917283010010F5040BC87238880900F10000993092516195800AE8329BFD4697D9EC37");
    TEST_ASSERT_TRUE(d.ok);
    TEST_ASSERT_EQUAL_STRING("27838890001", d.from.c_str());
    TEST_ASSERT_FALSE(d.international);
    TEST_ASSERT_EQUAL_STRING("hellohello", d.text.c_str());
    TEST_ASSERT_EQUAL_INT64(922713419, d.sentAt);
    TEST_ASSERT_EQUAL(1, d.total);
}

static void test_deliver_named_sender() {
    Deliver d = parseDeliver("00" "04" "06D0CEE714" "00" "00" "62217002740040" "02C834");
    TEST_ASSERT_TRUE(d.ok);
    TEST_ASSERT_TRUE(d.named);
    TEST_ASSERT_EQUAL_STRING("NOS", d.from.c_str());
    TEST_ASSERT_EQUAL_STRING("Hi", d.text.c_str());
    TEST_ASSERT_EQUAL_INT64(1796672820, d.sentAt);
}

static void test_deliver_ucs2_part() {
    Deliver d = parseDeliver("00" "44" "0C91539121436587" "00" "08" "62217002740040" "08" "050003070202" "00E3");
    TEST_ASSERT_TRUE(d.ok);
    TEST_ASSERT_TRUE(d.international);
    TEST_ASSERT_EQUAL_STRING("+351912345678", d.from.c_str());
    TEST_ASSERT_EQUAL_STRING("ã", d.text.c_str());
    TEST_ASSERT_EQUAL(7, d.ref);
    TEST_ASSERT_EQUAL(2, d.total);
    TEST_ASSERT_EQUAL(2, d.seq);
}

static void test_deliver_gsm_part_with_fill() {
    Deliver d = parseDeliver("00" "44" "0C91539121436587" "00" "00" "62217002740040" "08" "05000301020182");
    TEST_ASSERT_TRUE(d.ok);
    TEST_ASSERT_EQUAL_STRING("A", d.text.c_str());
    TEST_ASSERT_EQUAL(1, d.ref);
    TEST_ASSERT_EQUAL(1, d.seq);
}

static void test_deliver_euro_and_rejects() {
    Deliver d = parseDeliver("00" "04" "0C91539121436587" "00" "00" "62217002740040" "029B32");
    TEST_ASSERT_EQUAL_STRING("€", d.text.c_str());
    TEST_ASSERT_FALSE(parseDeliver("0006").ok);   // a status report, not a delivered SMS
    TEST_ASSERT_FALSE(parseDeliver("00").ok);
}

int main() {
    UNITY_BEGIN();
    RUN_TEST(test_single_gsm);
    RUN_TEST(test_gsm_split_161_and_400);
    RUN_TEST(test_unicode_single);
    RUN_TEST(test_unicode_75);
    RUN_TEST(test_euro_not_cut);
    RUN_TEST(test_emoji_not_cut);
    RUN_TEST(test_invalid_utf8);
    RUN_TEST(test_pdu_hellohello);
    RUN_TEST(test_pdu_extension_char);
    RUN_TEST(test_pdu_odd_digits_national);
    RUN_TEST(test_pdu_ucs2_multipart);
    RUN_TEST(test_pdu_gsm_multipart_padding);
    RUN_TEST(test_pdu_rejects);
    RUN_TEST(test_status_report);
    RUN_TEST(test_deliver_public_example);
    RUN_TEST(test_deliver_named_sender);
    RUN_TEST(test_deliver_ucs2_part);
    RUN_TEST(test_deliver_gsm_part_with_fill);
    RUN_TEST(test_deliver_euro_and_rejects);
    return UNITY_END();
}
