<?xml version="1.0" encoding="UTF-8"?>
<schema xmlns="http://purl.oclc.org/dsdl/schematron"
        xmlns:u="urn:readable-rules"
        xmlns:xsl="http://www.w3.org/1999/XSL/Transform">
    <let name="expected" value="'3.0'"/>
    <xsl:function name="u:check">
        <xsl:param name="value"/>
        <xsl:choose>
            <xsl:when test="$value = $expected">
                <xsl:variable name="result" select="'ok'"/>
                <xsl:sequence select="$result"/>
            </xsl:when>
            <xsl:otherwise><xsl:sequence select="'wrong'"/></xsl:otherwise>
        </xsl:choose>
    </xsl:function>
    <xsl:function name="u:multiple">
        <xsl:param name="first"/>
        <xsl:param name="second"/>
        <xsl:param name="third"/>
        <xsl:param name="fourth"/>
        <xsl:choose>
            <xsl:when test="$first = 'a'"><xsl:sequence select="$fourth"/></xsl:when>
            <xsl:otherwise><xsl:sequence select="$third"/></xsl:otherwise>
        </xsl:choose>
    </xsl:function>
    <pattern>
        <let name="codes" value="('326', '380')"/>
        <rule context="root">
            <let name="value" value="'3.0'"/>
            <let name="class-text" value="'\MMNewmedia\Schematron\Compiler\XPathValue'"/>
            <assert id="SIMPLE" test="true()">Simple rule</assert>
            <assert id="SCOPED" test="u:check($value) = 'ok' and '380' = $codes">Scoped values</assert>
            <assert id="QUANTIFIED" test="some $item in item satisfies $item = $expected">Quantified value</assert>
            <assert id="DECIMAL" test="xs:decimal('0.1') + xs:decimal('0.20000000000000000001') = xs:decimal('0.30000000000000000001')">Decimal precision</assert>
            <assert id="CAPTURES" test="u:multiple('a', 'b', 'c', 'd') = 'd'">Multiple captures</assert>
            <assert id="LITERAL" test="$class-text = '\MMNewmedia\Schematron\Compiler\XPathValue'">Literal class name</assert>
            <assert id="BOOLEAN" test="exists(item) and count(item) &gt; 0 and '380' = $codes and $value = $expected">Nested boolean expressions</assert>
            <assert id="PRECEDENCE" test="true() or false() and false()">Boolean precedence</assert>
            <assert id="FALSE" test="false() or true() and false()">False boolean result</assert>
            <assert id="NORMALIZE" test="normalize-space(item) = '3.0' and normalize-space(missing) = '' and normalize-space('  one  two ') = 'one two'">Whitespace normalization</assert>
        </rule>
        <rule context="item">
            <assert id="NODES" test="count(.) = 1">Node context</assert>
            <assert id="NORMALIZE-CONTEXT" test="normalize-space() = normalize-space(.)">Default normalization context</assert>
        </rule>
    </pattern>
</schema>
