Feature: Guest visibility of highlight sources
  Guests can read a public highlight with a nonblank r reference or a locally
  readable Nostr source.

  Scenario: Guests see text citations and web links without a Nostr source
    Given a highlight has r tags "Book, page 17" and "https://example.test/book"
    And the highlight has no Nostr event reference
    When a guest opens the highlight from the feed
    Then the page shows "Book, page 17" as text and the web address as a link
    And the page shows no Nostr preview

  Scenario: A text reference survives a missing Nostr source
    Given a highlight has an r tag "Print edition" and references a missing event
    When a guest opens the highlights feed
    Then the highlight shows "Print edition" without a Nostr preview

  Scenario: A guest sees a highlight with a locally readable source
    Given a highlight references a locally stored readable event
    When an anonymous reader opens a highlight feed
    Then the highlight is displayed with its source

  Scenario: A missing event alone does not qualify a highlight for guests
    Given a highlight references only an event missing from the local database
    When an anonymous reader opens a highlight feed
    Then the highlight is omitted

  Scenario: An exact reference does not fall forward to a coordinate revision
    Given a highlight references a missing event by its "e" tag
    And the highlight also references a locally stored newer revision by its "a" tag
    When an anonymous reader opens a highlight feed
    Then the highlight is omitted

  Scenario: A guest cannot open a highlight whose only source is missing
    Given a highlight references only an event missing from the local database
    When an anonymous reader opens the highlight event page
    Then the response is not found

  Scenario: A logged-in reader keeps the existing missing-source behavior
    Given a highlight references an event missing from the local database
    When a logged-in reader opens a highlight feed
    Then the highlight remains visible

  Scenario: An embedded highlight is checked when cached content is rendered
    Given cached content embeds a highlight whose source is missing locally
    When an anonymous reader opens that content
    Then the highlight is omitted
    When its source is stored locally
    And the same cached content is rendered for an anonymous reader
    Then the highlight is displayed

  Scenario: A missing source hides a quoted highlight but not its reply
    Given a reply has a highlight as its root event
    And the highlight source is missing from the local database
    When an anonymous reader opens the reply
    Then the reply is displayed without the highlight card

  Scenario: A standalone highlight can be read from its signed projection
    Given the Highlight projection contains a valid signed event absent from the generic event store
    And its source is readable locally
    When a reader opens the highlight permalink
    Then the page displays the quote and a separate link to its source

  Scenario: Standalone interactions stay attached to the highlight
    Given a highlight and its source are readable locally
    When a reader comments on, likes, reposts, bookmarks, or zaps the highlight
    Then the signed interaction references the exact highlight event ID
    And the source receives no interaction
