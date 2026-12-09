Feature: NIP-32 labels in Bookshelf
  Readers see a publication's language without confusing it with other labels.

  Scenario: A license label precedes a language label
    Given a publication has the label "Public Domain (US)" in namespace "license"
    And the publication has the label "en" in namespace "ISO-639-1"
    When the publication is displayed in Bookshelf
    Then its language is "en"

  Scenario: A publication has no language label
    Given a publication has a license label but no non-empty "ISO-639-1" label
    When the publication is displayed in Bookshelf
    Then no language is displayed
